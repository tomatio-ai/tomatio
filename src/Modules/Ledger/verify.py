#!/usr/bin/env python3
"""Check a TomaTío ledger evidence bundle without the brain.

Run it inside the unpacked bundle:

    python3 verify.py            # every check, plus openssl and ots when installed
    python3 verify.py --offline  # skip openssl and ots

Needs only Python 3. With the `cryptography` package installed it also checks
the brain's Ed25519 signatures and the passkey sign-offs. Exit code 0 means
every check that ran passed; 1 means something does not add up.

The hashes it redoes (see README.md):
  content = SHA-256("tomatio-ledger-content-v1\\0" || salt || data_json)
  leaf    = SHA-256(0x00 || leaf_input), leaf_input = canonical(header + {"content": content})
  root    = RFC 6962 Merkle tree of the batch's leaves (audit path: RFC 9162 2.1.3.2)
  seal    = SHA-256(0x02 || batch header)
"""

import base64
import hashlib
import json
import os
import shutil
import subprocess
import sys

CONTENT_DOMAIN = b"tomatio-ledger-content-v1\x00"
SEAL_SIG_DOMAIN = b"tomatio-ledger-seal-v1\x00"
EVIDENCE_DOMAIN = b"tomatio-ledger-evidence-v1\x00"
SIGNOFF_DOMAIN = b"tomatio-ledger-signoff-v1\x00"
OTS_PREFIX = b"\x00OpenTimestamps\x00\x00Proof\x00\xbf\x89\xe2\xe8\x84\xe8\x92\x94" + b"\x01" + b"\x08"
OID_TSTINFO = bytes.fromhex("2a864886f70d0109100104")

try:
    from cryptography.hazmat.primitives import hashes, serialization
    from cryptography.hazmat.primitives.asymmetric import ec, ed25519, padding
    from cryptography.exceptions import InvalidSignature
    HAVE_CRYPTO = True
except Exception:  # pragma: no cover - depends on the machine
    HAVE_CRYPTO = False


class Report:
    def __init__(self):
        self.failures = []
        self.warnings = []
        self.passed = 0
        self.skipped = []

    def ok(self, condition, message):
        if condition:
            self.passed += 1
        else:
            self.failures.append(message)
        return condition

    def warn(self, message):
        self.warnings.append(message)

    def skip(self, message):
        if message not in self.skipped:
            self.skipped.append(message)


def sha256(data):
    return hashlib.sha256(data).digest()


def canonical(value):
    """The same bytes PHP's Canonical::encode() writes (PHP escapes U+2028 and U+2029)."""
    text = json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=False)
    return text.replace("\u2028", "\\u2028").replace("\u2029", "\\u2029").encode("utf-8")


def b64url_decode(text):
    text = text or ""
    return base64.urlsafe_b64decode(text + "=" * (-len(text) % 4))


def b64url(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def merkle_node(left, right):
    return sha256(b"\x01" + left + right)


def merkle_root(leaves):
    if len(leaves) == 1:
        return leaves[0]
    k = 1
    while k << 1 < len(leaves):
        k <<= 1
    return merkle_node(merkle_root(leaves[:k]), merkle_root(leaves[k:]))


def verify_path(leaf, index, size, path, root):
    """RFC 9162 section 2.1.3.2."""
    if index < 0 or index >= size:
        return False
    fn, sn, r = index, size - 1, leaf
    for p in path:
        if sn == 0:
            return False
        if fn & 1 or fn == sn:
            r = merkle_node(p, r)
            if not fn & 1:
                while fn != 0 and not fn & 1:
                    fn >>= 1
                    sn >>= 1
        else:
            r = merkle_node(r, p)
        fn >>= 1
        sn >>= 1
    return sn == 0 and r == root


def der_items(data):
    out, i = [], 0
    while i < len(data):
        if i + 2 > len(data):
            raise ValueError("truncated DER")
        tag, length = data[i], data[i + 1]
        i += 2
        if length & 0x80:
            count = length & 0x7F
            if count == 0 or count > 4:
                raise ValueError("unsupported DER length")
            length = int.from_bytes(data[i:i + count], "big")
            i += count
        if i + length > len(data):
            raise ValueError("truncated DER")
        out.append((tag, data[i:i + length]))
        i += length
    return out


def tsr_imprint(der):
    """The hash a TimeStampResp stamps, and its genTime."""
    resp = der_items(der_items(der)[0][1])
    status = int.from_bytes(der_items(resp[0][1])[0][1], "big")
    if status not in (0, 1) or len(resp) < 2:
        raise ValueError("the timestamp was refused (status %d)" % status)
    content_info = der_items(resp[1][1])
    signed_data = der_items(der_items(content_info[1][1])[0][1])
    for tag, value in signed_data:
        if tag != 0x30:
            continue
        encap = der_items(value)
        if len(encap) == 2 and encap[0] == (0x06, OID_TSTINFO) and encap[1][0] == 0xA0:
            tst = der_items(der_items(der_items(encap[1][1])[0][1])[0][1])
            imprint = der_items(tst[2][1])[1][1]
            return imprint.hex(), tst[4][1].decode("ascii", "replace")
    raise ValueError("no TSTInfo in the token")


def ca_bundle():
    try:
        import certifi  # noqa: F401
        return certifi.where()
    except Exception:
        pass
    for path in ("/etc/ssl/cert.pem", "/etc/ssl/certs/ca-certificates.crt", "/etc/pki/tls/certs/ca-bundle.crt"):
        if os.path.exists(path):
            return path
    return None


def check_ed25519(pub_hex, message, sig_b64):
    key = ed25519.Ed25519PublicKey.from_public_bytes(bytes.fromhex(pub_hex))
    try:
        key.verify(base64.b64decode(sig_b64), message)
        return True
    except InvalidSignature:
        return False


def check_passkey(data):
    public = serialization.load_der_public_key(base64.b64decode(data["public_key"]))
    signed = b64url_decode(data["authenticator_data"]) + sha256(b64url_decode(data["client_data_json"]))
    signature = b64url_decode(data["signature"])
    alg = int(data.get("alg", 0))
    try:
        if alg == -7:
            public.verify(signature, signed, ec.ECDSA(hashes.SHA256()))
        elif alg == -257:
            public.verify(signature, signed, padding.PKCS1v15(), hashes.SHA256())
        elif alg == -8:
            public.verify(signature, signed)
        else:
            return None
        return True
    except InvalidSignature:
        return False


def read(name):
    with open(name, "rb") as handle:
        return handle.read()


def main(argv):
    offline = "--offline" in argv
    here = os.path.dirname(os.path.abspath(__file__))
    os.chdir(here)
    rep = Report()

    # 1. Every file is the one the manifest lists.
    manifest_bytes = read("manifest.json")
    manifest = json.loads(manifest_bytes)
    for name, digest in sorted(manifest.get("files", {}).items()):
        if not os.path.exists(name):
            rep.ok(False, "%s is missing" % name)
            continue
        rep.ok(hashlib.sha256(read(name)).hexdigest() == digest, "%s was changed after export" % name)

    listed = set(manifest.get("files", {})) | {"manifest.json", "manifest.sig"}
    for folder, _dirs, names in os.walk("."):
        for name in names:
            path = os.path.relpath(os.path.join(folder, name), ".").replace(os.sep, "/")
            if path not in listed and not path.startswith("__pycache__/"):
                rep.warn("%s is not part of the export (not in manifest.json)" % path)

    brain = json.loads(read("brain.json"))
    brain_key = brain.get("public_key")

    if os.path.exists("manifest.sig"):
        if not brain_key:
            rep.ok(False, "manifest.sig is present but brain.json has no public key")
        elif HAVE_CRYPTO:
            message = EVIDENCE_DOMAIN + sha256(manifest_bytes)
            rep.ok(check_ed25519(brain_key, message, read("manifest.sig").decode("ascii").strip()), "the brain's signature on manifest.json does not verify")
        else:
            rep.skip("signatures not checked: install cryptography (pip install cryptography)")
    else:
        rep.warn("the bundle is not signed by the brain (no manifest.sig)")

    # 2. Batches: seal, chain, timestamps, brain signature.
    entries = json.loads(read("entries.json"))
    batches = {}
    for name in sorted(os.listdir("batches")) if os.path.isdir("batches") else []:
        if name.endswith(".json"):
            batch = json.loads(read(os.path.join("batches", name)))
            batches[int(batch["seq"])] = batch

    for seq in sorted(batches):
        batch = batches[seq]
        header = json.loads(batch["header"])
        seal = batch["seal"]
        rep.ok(hashlib.sha256(b"\x02" + batch["header"].encode("utf-8")).hexdigest() == seal, "batch %d: the seal does not match its header" % seq)
        rep.ok(header.get("seq") == seq and header.get("root") == batch.get("merkle_root"), "batch %d: its header and its row differ" % seq)
        if seq - 1 in batches:
            rep.ok(header.get("prev") == batches[seq - 1]["seal"], "batch %d: it does not follow batch %d (the chain is broken)" % (seq, seq - 1))

        tsr = os.path.join("batches", "%d.tsr" % seq)
        if os.path.exists(tsr):
            try:
                imprint, gen_time = tsr_imprint(read(tsr))
                rep.ok(imprint == seal, "batch %d: the RFC 3161 token stamps another hash" % seq)
            except ValueError as error:
                rep.ok(False, "batch %d: the RFC 3161 token is not readable (%s)" % (seq, error))
            if not offline:
                openssl = shutil.which("openssl")
                bundle = ca_bundle()
                if openssl and bundle:
                    run = subprocess.run([openssl, "ts", "-verify", "-digest", seal, "-in", tsr, "-CAfile", bundle], capture_output=True, text=True)
                    if run.returncode == 0:
                        rep.passed += 1
                    else:
                        rep.warn("batch %d: openssl could not confirm the timestamp authority's signature (its root may not be in %s): %s" % (seq, bundle, ((run.stdout + run.stderr).strip().splitlines() or [""])[-1]))
                else:
                    rep.skip("RFC 3161 signatures not checked: openssl or a CA bundle is missing")
        else:
            rep.warn("batch %d has no RFC 3161 timestamp" % seq)

        ots = os.path.join("batches", "%d.ots" % seq)
        if os.path.exists(ots):
            data = read(ots)
            rep.ok(data.startswith(OTS_PREFIX) and data[len(OTS_PREFIX):len(OTS_PREFIX) + 32].hex() == seal, "batch %d: the OpenTimestamps proof is for another hash" % seq)
            if not offline:
                client = shutil.which("ots")
                if client:
                    run = subprocess.run([client, "verify", "-d", seal, ots], capture_output=True, text=True)
                    if run.returncode == 0:
                        rep.passed += 1
                    else:
                        rep.warn("batch %d: ots could not confirm the Bitcoin attestation yet: %s" % (seq, ((run.stdout + run.stderr).strip().splitlines() or [""])[-1]))
                else:
                    rep.skip("Bitcoin attestations not checked: install the OpenTimestamps client (pip install opentimestamps-client)")
        else:
            rep.warn("batch %d has no OpenTimestamps proof" % seq)

        if batch.get("brain_sig"):
            if HAVE_CRYPTO and batch.get("brain_key"):
                rep.ok(check_ed25519(batch["brain_key"], SEAL_SIG_DOMAIN + bytes.fromhex(seal), batch["brain_sig"]), "batch %d: the brain's signature on the seal does not verify" % seq)
                known = brain.get("known_keys") or ([brain_key] if brain_key else [])
                if batch["brain_key"] not in known:
                    rep.warn("batch %d was signed by a key brain.json does not list" % seq)
            elif not HAVE_CRYPTO:
                rep.skip("signatures not checked: install cryptography (pip install cryptography)")

    # 3. Entries: content, leaf, audit path.
    leaves_by_id = {}
    for entry in entries:
        eid = entry["entry_id"]
        content = entry["content_hash"]
        if not entry.get("erased"):
            salt = bytes.fromhex(entry["salt"])
            rep.ok(hashlib.sha256(CONTENT_DOMAIN + salt + entry["data_json"].encode("utf-8")).hexdigest() == content, "entry %d: its content does not match its content hash" % eid)
        header = dict(entry["header"])
        header["content"] = content
        rep.ok(canonical(header) == entry["leaf_input"].encode("utf-8"), "entry %d: leaf_input is not its header and content hash" % eid)
        leaf = hashlib.sha256(b"\x00" + entry["leaf_input"].encode("utf-8")).hexdigest()
        rep.ok(leaf == entry["leaf_hash"], "entry %d: its leaf hash does not match" % eid)
        leaves_by_id[eid] = entry["leaf_hash"]

        merkle = entry["merkle"]
        seq = int(entry["batch"]["seq"])
        batch = batches.get(seq)
        if not rep.ok(batch is not None, "entry %d: its batch %d is not in the bundle" % (eid, seq)):
            continue
        rep.ok(merkle["root"] == batch["merkle_root"], "entry %d: its Merkle root is not batch %d's" % (eid, seq))
        rep.ok(
            verify_path(bytes.fromhex(entry["leaf_hash"]), int(merkle["index"]), int(merkle["tree_size"]), [bytes.fromhex(p) for p in merkle["path"]], bytes.fromhex(batch["merkle_root"])),
            "entry %d: its audit path does not lead to batch %d's root" % (eid, seq),
        )
        rep.ok(int(merkle["tree_size"]) == int(json.loads(batch["header"]).get("count", -1)), "entry %d: its tree size is not batch %d's entry count" % (eid, seq))

    # 4. Passkey sign-offs.
    signoffs = json.loads(read("signoffs.json")) if os.path.exists("signoffs.json") else []
    for signoff in signoffs:
        data = signoff["data"]
        sid = signoff["signoff_entry_id"]
        leaves = [bytes.fromhex(h) for h in data.get("leaves", [])]
        if not rep.ok(len(leaves) > 0 and len(leaves) == len(data.get("entries", [])), "sign-off %d: it lists no leaves, or not one per entry" % sid):
            continue
        root = merkle_root(leaves)
        rep.ok(root.hex() == data.get("root"), "sign-off %d: its root is not the Merkle root of its leaves" % sid)
        challenge = sha256(SIGNOFF_DOMAIN + root)
        rep.ok(challenge.hex() == data.get("challenge"), "sign-off %d: its challenge is not derived from its root" % sid)
        for entry_id, leaf in zip(data.get("entries", []), data.get("leaves", [])):
            if entry_id in leaves_by_id:
                rep.ok(leaves_by_id[entry_id] == leaf, "sign-off %d: it signed another version of entry %d" % (sid, entry_id))
        try:
            client = json.loads(b64url_decode(data["client_data_json"]))
            rep.ok(client.get("type") == "webauthn.get", "sign-off %d: clientDataJSON is not an assertion" % sid)
            rep.ok(client.get("challenge") == b64url(challenge), "sign-off %d: the passkey signed another challenge" % sid)
        except (ValueError, KeyError):
            rep.ok(False, "sign-off %d: clientDataJSON is not readable" % sid)
        if HAVE_CRYPTO:
            result = check_passkey(data)
            if result is None:
                rep.skip("sign-off %d: algorithm %s not checked" % (sid, data.get("alg")))
            else:
                rep.ok(result, "sign-off %d: the passkey signature does not verify" % sid)
        else:
            rep.skip("signatures not checked: install cryptography (pip install cryptography)")

    print("TomaTío ledger evidence: %d entries, %d batches, %d sign-offs" % (len(entries), len(batches), len(signoffs)))
    print("%d checks passed" % rep.passed)
    for line in rep.skipped:
        print("not checked: " + line)
    for line in rep.warnings:
        print("warning: " + line)
    for line in rep.failures:
        print("FAILED: " + line)
    if rep.failures:
        print("The bundle does NOT verify.")
        return 1
    print("The bundle verifies.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
