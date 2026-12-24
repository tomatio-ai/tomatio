<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\DataStore\TioDay;
use AgentBrain\Modules\Guests\Gate;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\MasterRole;
use AgentBrain\Modules\Identity\Scopes;

/**
 * #1381 (B331): who is on each project, people and agents, and what each
 * one can read and write. The Team page (/a/team) and the team-access-get tool
 * both read this, so a person and their AI see the same answer.
 *
 * Nothing here decides access. Every mark comes from the checks the brain
 * enforces: Projects::readableScopes() for read (it never counts another
 * person's private scope, whatever the grants say) and Scopes::canWrite()
 * for write on a scope the account reads. Scopes outside every project
 * use Scopes::canRead() and Scopes::canWrite() directly.
 * tests/integration/Projects/TeamAccessTest pins the marks to those checks.
 *
 * Who sees what:
 * - A curator or an administrator (Projects::mayManage) sees every active
 *   project and every scope in it, with "Edit in admin" links.
 * - Anyone else sees only the projects where they read a scope, and in
 *   them only the scopes they read. A scope they cannot read is left out
 *   whole, its name included, and so is anyone whose only access is to it.
 * - Names only: never an email, a login, a token or a key.
 */
final class TeamAccess {

	/** At most this many accounts are looked at (the same cap as Projects::members()). */
	public const MAX_USERS = 2000;

	/** The marks: read, write, both. */
	public const READ  = 'r';
	public const WRITE = 'w';
	public const BOTH  = 'rw';

	/** A curator or an administrator: sees every project (the same rule as TomaTío > Projects). */
	public static function seesAll( int $viewerId ): bool {
		return $viewerId > 0 && ! self::isAgent( $viewerId ) && Projects::mayManage( $viewerId );
	}

	/**
	 * The whole model for one viewer: the projects they may see, then the
	 * scopes outside every project ("Across the brain").
	 *
	 * @return array{viewer: array{curator: bool}, brain: array{name: string, slug: string}, projects: list<array<string, mixed>>, brain_wide: array<string, mixed>|null, admin: array<string, string>}
	 */
	public static function forViewer( int $viewerId, string $onlySlug = '' ): array {
		$all      = self::seesAll( $viewerId );
		$users    = $viewerId > 0 ? self::users() : [];
		$projects = [];
		$inSome   = [];
		foreach ( Projects::all() as $project ) {
			foreach ( Projects::scopes( (int) $project['id'] ) as $link ) {
				$inSome[ $link['scope_id'] ] = true;
			}
			if ( $onlySlug !== '' && $project['slug'] !== $onlySlug ) {
				continue;
			}
			$card = $viewerId > 0 ? self::projectCard( $project, $viewerId, $all, $users ) : null;
			if ( $card !== null ) {
				$projects[] = $card;
			}
		}

		$brainSlug = \AgentBrain\Modules\Backlog\Projects::slug();
		$wide      = $viewerId > 0 && ( $onlySlug === '' || $onlySlug === $brainSlug ) ? self::brainCard( $viewerId, $all, $users, $inSome ) : null;

		return [
			'viewer'     => [ 'curator' => $all ],
			'brain'      => [
				'name' => trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
				'slug' => $brainSlug,
			],
			'projects'   => $projects,
			'brain_wide' => $wide,
			'admin'      => $all ? [
				'projects' => AdminPage::url( [] ),
				'scopes'   => add_query_arg( [ 'page' => \AgentBrain\Modules\ScopesAdmin\Page::SLUG ], admin_url( 'admin.php' ) ),
			] : [],
		];
	}

	/**
	 * One project as the viewer may see it, or null when they may not.
	 *
	 * @param array<string, mixed> $project A Projects::get() row.
	 * @param int[]                $users
	 * @return array<string, mixed>|null
	 */
	public static function projectCard( array $project, int $viewerId, bool $all, array $users ): ?array {
		$projectId = (int) $project['id'];
		$links     = Projects::scopes( $projectId );
		$visible   = $all ? array_column( $links, 'scope_id' ) : Projects::readableScopes( $projectId, $viewerId );
		if ( $visible === [] && ! $all ) {
			return null;
		}
		$visible = array_flip( array_map( 'intval', $visible ) );

		$scopes = [];
		foreach ( $links as $link ) {
			if ( ! isset( $visible[ $link['scope_id'] ] ) ) {
				continue;
			}
			$scopes[] = self::scopeRow( (int) $link['scope_id'], (string) $link['role'], (int) $link['owner_id'], $all, AdminPage::url( [ 'project' => $projectId ] ) );
		}

		$checks = new Scopes();
		$people = [];
		foreach ( $users as $userId ) {
			$reads  = array_flip( Projects::readableScopes( $projectId, $userId ) );
			$access = [];
			foreach ( $scopes as $scope ) {
				$mark = self::mark( isset( $reads[ $scope['id'] ] ), $checks->canWrite( $userId, $scope['id'] ) );
				if ( $mark !== '' ) {
					$access[ (string) $scope['id'] ] = $mark;
				}
			}
			if ( $access === [] ) {
				continue;
			}
			$row             = self::person( $userId, $all );
			$row['access']   = $access;
			$row['by_rule']  = Visibility::byRule( $projectId, $userId );
			$row['read_only'] = $row['by_rule'] && Visibility::level( $projectId, $userId ) === Visibility::READ;
			$people[]        = $row;
		}

		return [
			'id'         => $projectId,
			'slug'       => (string) $project['slug'],
			'name'       => (string) $project['name'],
			'visibility' => (string) $project['visibility'],
			'scopes'     => $scopes,
			'people'     => self::ordered( $people ),
			'edit'       => $all ? AdminPage::url( [ 'project' => $projectId ] ) : '',
		];
	}

	/**
	 * The scopes in no project, as the viewer may see them, with who reads
	 * and writes each; a curator also sees people and agents with no access
	 * anywhere, so nobody is missing from the page. Null when there is
	 * nothing to show.
	 *
	 * @param int[]             $users
	 * @param array<int, true>  $inSome scope id => in a project
	 * @return array<string, mixed>|null
	 */
	public static function brainCard( int $viewerId, bool $all, array $users, array $inSome ): ?array {
		$checks   = new Scopes();
		$ids      = $all ? self::allScopeIds() : $checks->readScopeIds( $viewerId );
		$scopeAdm = $all ? add_query_arg( [ 'page' => \AgentBrain\Modules\ScopesAdmin\Page::SLUG ], admin_url( 'admin.php' ) ) : '';
		$scopes   = [];
		foreach ( $ids as $scopeId ) {
			if ( isset( $inSome[ $scopeId ] ) || ! ScopeKind::exists( (int) $scopeId ) ) {
				continue;
			}
			$kind     = ScopeKind::of( (int) $scopeId );
			$scopes[] = self::scopeRow( (int) $scopeId, $kind === ScopeKind::PRIVATE ? Projects::ROLE_PRIVATE : Projects::ROLE_SHARED, ScopeKind::owner( (int) $scopeId ), $all, $scopeAdm );
		}

		$people = [];
		$onAny  = [];
		foreach ( $users as $userId ) {
			$access = [];
			foreach ( $scopes as $scope ) {
				$mark = self::mark( $checks->canRead( $userId, $scope['id'] ), $checks->canWrite( $userId, $scope['id'] ) );
				if ( $mark !== '' ) {
					$access[ (string) $scope['id'] ] = $mark;
				}
			}
			if ( $access === [] && ! ( $all && self::onNoProject( $userId, $inSome, $onAny ) ) ) {
				continue;
			}
			$row              = self::person( $userId, $all );
			$row['access']    = $access;
			$row['by_rule']   = false;
			$row['read_only'] = false;
			$people[]         = $row;
		}
		if ( $scopes === [] && $people === [] ) {
			return null;
		}

		return [
			'id'         => 0,
			'slug'       => \AgentBrain\Modules\Backlog\Projects::slug(),
			'name'       => __( 'Across the brain', 'tomatio' ),
			'visibility' => '',
			'scopes'     => $scopes,
			'people'     => self::ordered( $people ),
			'edit'       => $scopeAdm,
		];
	}

	/**
	 * The plain answer to "who can write to project X?" for the tool: each
	 * project the caller may see, with who reads and who writes it.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function summary( int $viewerId, string $onlySlug = '' ): array {
		$model = self::forViewer( $viewerId, $onlySlug );
		$cards = $model['projects'];
		if ( $model['brain_wide'] !== null ) {
			$cards[] = $model['brain_wide'];
		}
		$out = [];
		foreach ( $cards as $card ) {
			$names = [];
			foreach ( $card['scopes'] as $scope ) {
				$names[ (string) $scope['id'] ] = $scope['name'];
			}
			$people = [];
			foreach ( $card['people'] as $row ) {
				$reads  = [];
				$writes = [];
				foreach ( $row['access'] as $scopeId => $mark ) {
					if ( str_contains( $mark, self::READ ) ) {
						$reads[] = $names[ $scopeId ] ?? (string) $scopeId;
					}
					if ( str_contains( $mark, self::WRITE ) ) {
						$writes[] = $names[ $scopeId ] ?? (string) $scopeId;
					}
				}
				$people[] = array_filter(
					[
						'name'      => $row['name'],
						'kind'      => $row['kind'],
						'role'      => $row['role'],
						'for'       => $row['for'],
						'read_only' => $row['read_only'] ? true : null,
						'status'    => $row['status'] !== '' ? $row['status'] : null,
						'reads'     => $reads,
						'writes'    => $writes,
					],
					static fn ( $v ): bool => $v !== null && $v !== ''
				);
			}
			$out[] = [
				'project'    => $card['slug'],
				'name'       => $card['name'],
				'visibility' => $card['visibility'],
				'scopes'     => array_map( static fn ( array $s ): array => [ 'name' => $s['name'], 'role' => $s['role'] ], $card['scopes'] ),
				'people'     => $people,
			];
		}

		return $out;
	}

	/** The mark for one account on one scope: rw, r, w (write held without read) or ''. */
	public static function mark( bool $read, bool $write ): string {
		return $read ? ( $write ? self::BOTH : self::READ ) : ( $write ? self::WRITE : '' );
	}

	/* ------------------------------------------------------------------ */
	/* Rows                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array{id: int, name: string, role: string, owner: string, edit: string}
	 */
	private static function scopeRow( int $scopeId, string $role, int $ownerId, bool $all, string $edit ): array {
		$term = get_term( $scopeId, Scopes::TAXONOMY );

		return [
			'id'    => $scopeId,
			'name'  => $term instanceof \WP_Term ? wp_specialchars_decode( (string) $term->name, ENT_QUOTES ) : '#' . $scopeId,
			'role'  => $role,
			'owner' => $role === Projects::ROLE_PRIVATE && $ownerId > 0 ? self::name( $ownerId ) : '',
			'edit'  => $all ? $edit : '',
		];
	}

	/**
	 * One person or agent: name, kind, role, who an agent works for.
	 *
	 * @return array{id: int, name: string, kind: string, role: string, for: string, for_id: int, parent: string, master: bool, observer: bool, status: string, edit: string, blocked?: list<array{agent: string, needs: list<string>}>, fix?: string, self?: bool}
	 */
	private static function person( int $userId, bool $all ): array {
		$agent  = self::isAgent( $userId );
		$behind = $agent ? Visibility::personBehind( $userId ) : 0;
		$parent = $agent ? AgentMeta::parentOf( $userId ) : 0;
		$status = $agent ? (string) get_user_meta( $userId, AgentMeta::STATUS, true ) : '';

		return [
			'id'       => $userId,
			'name'     => self::name( $userId ),
			'kind'     => $agent ? 'agent' : 'human',
			'role'     => self::role( $userId, $agent ),
			'for'      => $behind > 0 ? self::name( $behind ) : '',
			'for_id'   => $behind,
			'parent'   => $parent > 0 ? self::name( $parent ) : '',
			'master'   => $agent && MasterRole::isMasterAgent( $userId ),
			'observer' => $agent && (string) get_user_meta( $userId, AgentMeta::CLASS_NAME, true ) === AgentMeta::CLASS_OBSERVER,
			'status'   => in_array( $status, [ AgentMeta::STATUS_SUSPENDED, AgentMeta::STATUS_REVOKED, AgentMeta::STATUS_PENDING ], true ) ? $status : '',
			'edit'     => $all ? ( $agent ? \AgentBrain\Modules\AgentView\Page::urlFor( $userId ) : admin_url( 'user-edit.php?user_id=' . $userId ) ) : '',
		] + ( $agent ? [] : self::blocked( $userId, $all ) );
	}

	/**
	 * #1451: a person whose agents all hold scopes they lack, so their AI
	 * cannot save: each such agent with the scopes it needs, and the
	 * profile where "Let me switch into ..." fixes it. Shown to curators and
	 * to the person themselves; empty when one of their agents qualifies.
	 *
	 * @return array{blocked?: list<array{agent: string, needs: list<string>}>, fix?: string, self?: bool}
	 */
	private static function blocked( int $userId, bool $all ): array {
		$self = $userId === (int) get_current_user_id();
		if ( ! $all && ! $self ) {
			return [];
		}
		if ( \AgentBrain\Modules\OAuth\RoleSwitching::agentsFor( $userId ) !== [] ) {
			return [];
		}
		$rows = \AgentBrain\Modules\OAuth\DefaultAgent::blockedAgents( $userId );
		if ( $rows === [] ) {
			return [];
		}

		return [
			'blocked' => array_map(
				static fn ( array $row ): array => [ 'agent' => (string) $row['agent']->display_name, 'needs' => array_values( array_map( 'strval', $row['names'] ) ) ],
				array_slice( $rows, 0, 5 )
			),
			'fix'     => $self ? admin_url( 'profile.php' ) : admin_url( 'user-edit.php?user_id=' . $userId ),
			'self'    => $self,
		];
	}

	/** admin, curator, member, or for an agent its class (lead, contributor, executor, observer). */
	private static function role( int $userId, bool $agent ): string {
		if ( $agent ) {
			$class = (string) get_user_meta( $userId, AgentMeta::CLASS_NAME, true );

			return in_array( $class, AgentMeta::CLASSES, true ) ? $class : 'agent';
		}
		$user  = get_userdata( $userId );
		$roles = $user instanceof \WP_User ? (array) $user->roles : [];
		if ( in_array( 'administrator', $roles, true ) ) {
			return 'admin';
		}

		return in_array( Capabilities::ROLE_CURATOR, $roles, true ) ? 'curator' : 'member';
	}

	/**
	 * A name to show: the first name, else the display name. A display name
	 * that is an email address (WordPress can make one from the login) is
	 * never shown; the account number stands in.
	 */
	public static function name( int $userId ): string {
		$name = TioDay::name( $userId );

		return str_contains( $name, '@' ) || trim( $name ) === '' ? sprintf( /* translators: %d: account number. */ __( 'Account %d', 'tomatio' ), $userId ) : $name;
	}

	/**
	 * People first by name, each followed by the agents that work for them;
	 * agents with nobody behind them (or behind someone not listed) last.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private static function ordered( array $rows ): array {
		$byName = static fn ( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] );
		$humans = array_values( array_filter( $rows, static fn ( array $r ): bool => $r['kind'] === 'human' ) );
		$agents = array_values( array_filter( $rows, static fn ( array $r ): bool => $r['kind'] === 'agent' ) );
		usort( $humans, $byName );
		usort( $agents, $byName );
		$out    = [];
		$placed = [];
		foreach ( $humans as $human ) {
			$out[] = $human;
			foreach ( $agents as $i => $agent ) {
				if ( (int) $agent['for_id'] === (int) $human['id'] ) {
					$out[]        = $agent;
					$placed[ $i ] = true;
				}
			}
		}
		foreach ( $agents as $i => $agent ) {
			if ( ! isset( $placed[ $i ] ) ) {
				$out[] = $agent;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Lookups                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Every account that can hold access: not a guest, not someone handed
	 * over (their access is gone and stays gone).
	 *
	 * @return int[]
	 */
	public static function users(): array {
		$ids = get_users( [ 'fields' => 'ID', 'number' => self::MAX_USERS, 'orderby' => 'display_name' ] );
		$out = [];
		foreach ( array_map( 'intval', (array) $ids ) as $userId ) {
			if ( Gate::isGuest( $userId ) ) {
				continue;
			}
			$out[] = $userId;
		}

		return $out;
	}

	public static function isAgent( int $userId ): bool {
		$user = $userId > 0 ? get_userdata( $userId ) : false;

		return $user instanceof \WP_User && in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true );
	}

	/** @return int[] */
	private static function allScopeIds(): array {
		$ids = get_terms( [ 'taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false, 'fields' => 'ids' ] );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : [];
	}

	/**
	 * Whether an account reads no scope that is in a project (so a curator
	 * sees it under "Across the brain" even with no access at all).
	 *
	 * @param array<int, true> $inSome
	 * @param array<int, bool> $memo
	 */
	private static function onNoProject( int $userId, array $inSome, array &$memo ): bool {
		if ( ! isset( $memo[ $userId ] ) ) {
			$memo[ $userId ] = array_intersect_key( array_flip( ( new Scopes() )->readScopeIds( $userId ) ), $inSome ) === [];
		}

		return $memo[ $userId ];
	}
}
