/**
 * #1264: My ledger and Settings > Ledger.
 *
 * - Adds a passkey (navigator.credentials.create) and sends the result to
 *   admin-ajax for the server to check.
 * - Signs the chosen entries (navigator.credentials.get) against the
 *   challenge the server made from their Merkle root.
 * - Copy buttons for the latest seal and the brain key.
 *
 * Vanilla JS, no build step. window.tomatioLedger holds ajaxUrl, nonce
 * and the text shown to the person.
 */
(function () {
	'use strict';

	var config = window.tomatioLedger || {};
	var text = config.text || {};

	function toBytes(b64u) {
		var b64 = b64u.replace(/-/g, '+').replace(/_/g, '/');
		while (b64.length % 4) {
			b64 += '=';
		}
		var raw = atob(b64);
		var out = new Uint8Array(raw.length);
		for (var i = 0; i < raw.length; i++) {
			out[i] = raw.charCodeAt(i);
		}
		return out.buffer;
	}

	function toB64u(buffer) {
		var bytes = new Uint8Array(buffer);
		var raw = '';
		for (var i = 0; i < bytes.length; i++) {
			raw += String.fromCharCode(bytes[i]);
		}
		return btoa(raw).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
	}

	function say(el, message) {
		if (el) {
			el.textContent = message;
		}
	}

	function post(action, fields) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', config.nonce || '');
		Object.keys(fields).forEach(function (key) {
			var value = fields[key];
			if (Array.isArray(value)) {
				value.forEach(function (item) {
					body.append(key + '[]', String(item));
				});
			} else {
				body.append(key, String(value));
			}
		});

		return fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (response) {
			return response.json().then(function (json) {
				if (!json || !json.success) {
					var message = json && json.data && json.data.message ? json.data.message : String(response.status);
					throw new Error(message);
				}
				return json.data;
			});
		});
	}

	function failed(el, error) {
		if (error && (error.name === 'NotAllowedError' || error.name === 'AbortError')) {
			say(el, text.cancelled || 'Cancelled.');
			return;
		}
		say(el, (text.failed || 'That did not work:') + ' ' + (error && error.message ? error.message : String(error)));
	}

	function supported() {
		return !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);
	}

	function addPasskey(button) {
		var status = document.getElementById('ab-ledger-pk-status');
		var labelField = document.getElementById('ab-ledger-pk-new-label');
		if (!supported()) {
			say(status, text.unsupported || 'Passkeys are not available here.');
			return;
		}

		button.disabled = true;
		say(status, text.working || '');

		post('tomatio_ledger_pk_reg_begin', {})
			.then(function (options) {
				var publicKey = {
					challenge: toBytes(options.challenge),
					rp: options.rp,
					user: {
						id: toBytes(options.user.id),
						name: options.user.name,
						displayName: options.user.displayName
					},
					pubKeyCredParams: options.pubKeyCredParams,
					timeout: options.timeout,
					attestation: options.attestation,
					authenticatorSelection: options.authenticatorSelection,
					excludeCredentials: (options.excludeCredentials || []).map(function (c) {
						return { type: c.type, id: toBytes(c.id) };
					})
				};
				return navigator.credentials.create({ publicKey: publicKey });
			})
			.then(function (credential) {
				return post('tomatio_ledger_pk_reg_finish', {
					clientDataJSON: toB64u(credential.response.clientDataJSON),
					attestationObject: toB64u(credential.response.attestationObject),
					label: labelField ? labelField.value : ''
				});
			})
			.then(function () {
				say(status, text.added || '');
				window.location.reload();
			})
			.catch(function (error) {
				failed(status, error);
			})
			.then(function () {
				button.disabled = false;
			});
	}

	function signSelected(button) {
		var status = document.getElementById('ab-ledger-sign-status');
		var form = document.getElementById('ab-ledger-sign-form');
		var ids = [];
		if (form) {
			form.querySelectorAll('input[name="entries[]"]:checked').forEach(function (box) {
				ids.push(box.value);
			});
		}
		if (!ids.length) {
			say(status, text.none || '');
			return;
		}
		if (!supported()) {
			say(status, text.unsupported || 'Passkeys are not available here.');
			return;
		}

		button.disabled = true;
		say(status, text.working || '');

		post('tomatio_ledger_sign_begin', { entries: ids })
			.then(function (options) {
				return navigator.credentials.get({
					publicKey: {
						challenge: toBytes(options.challenge),
						rpId: options.rpId,
						allowCredentials: (options.allowCredentials || []).map(function (c) {
							return { type: c.type, id: toBytes(c.id) };
						}),
						userVerification: options.userVerification,
						timeout: options.timeout
					}
				});
			})
			.then(function (assertion) {
				return post('tomatio_ledger_sign_finish', {
					id: toB64u(assertion.rawId),
					clientDataJSON: toB64u(assertion.response.clientDataJSON),
					authenticatorData: toB64u(assertion.response.authenticatorData),
					signature: toB64u(assertion.response.signature)
				});
			})
			.then(function () {
				say(status, text.signed || '');
				window.location.reload();
			})
			.catch(function (error) {
				failed(status, error);
			})
			.then(function () {
				button.disabled = false;
			});
	}

	function copy(button) {
		var field = document.getElementById(button.getAttribute('data-ab-ledger-copy'));
		if (!field) {
			return;
		}
		var done = function () {
			var was = button.textContent;
			button.textContent = text.copied || 'Copied.';
			window.setTimeout(function () {
				button.textContent = was;
			}, 1500);
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(field.value).then(done, function () {
				field.select();
			});
		} else {
			field.select();
			document.execCommand('copy');
			done();
		}
	}

	document.addEventListener('DOMContentLoaded', function () {
		var add = document.getElementById('ab-ledger-pk-add');
		if (add) {
			add.addEventListener('click', function () {
				addPasskey(add);
			});
		}

		var sign = document.getElementById('ab-ledger-sign');
		if (sign) {
			sign.addEventListener('click', function () {
				signSelected(sign);
			});
		}

		var all = document.getElementById('ab-ledger-select-all');
		if (all) {
			all.addEventListener('change', function () {
				document.querySelectorAll('#ab-ledger-sign-form input[name="entries[]"]').forEach(function (box) {
					box.checked = all.checked;
				});
			});
		}

		document.querySelectorAll('[data-ab-ledger-copy]').forEach(function (button) {
			button.addEventListener('click', function () {
				copy(button);
			});
		});
	});
})();
