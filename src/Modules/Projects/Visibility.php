<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Core\Hooks;
use AgentBrain\Modules\AgentId\AgentMeta;
use AgentBrain\Modules\Guests\Gate;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;

/**
 * #1311 (B307): who is on a project without being added by hand.
 *
 * A project is `team` or `private`:
 * - team: everyone on the team reads and writes the project's shared
 *   scopes, now and when they join, and loses that when they leave.
 * - private: only the people and agents given access on the project's page
 *   (Projects::setAccess), plus the administrators when the brain's
 *   setting says so (OPTION_ADMINS, off unless turned on).
 *
 * The team is the brain's administrators and curators, the people the
 * default team scope already goes to (Identity\DefaultScope): never an
 * agent on its own, never a guest, never someone handed over. Another
 * WordPress role (a subscriber on a site open to sign-ups) is no team
 * member; the `tomatio/team_roles` filter widens it. The agents a team
 * member issued come along with their person (observers read only), as
 * with a private scope in a project; `tomatio/team_rule_agents` turns
 * that off.
 *
 * The rule grants like any other grant (Scopes::grantBySystem, audited),
 * because a grant on the scope is what every read checks. It records each
 * grant it makes in the user meta META_RULE, and only ever takes back what
 * it recorded: access someone was given by hand is never removed by the
 * rule. It grants at these moments, and at no other:
 * - a project becomes a team project, gets a shared scope, or is restored
 *   (open());
 * - a person joins the team: gets the role, or comes back (join()).
 * It takes back when a project becomes private (settle()) and when a
 * person leaves the team (prune()). An agent made later gets the scopes
 * its person picks for it, never more (OAuth\NewAgent).
 *
 * Only a project's shared scopes, and only scopes of the shared kind: a
 * person's own scope is never granted by the rule (#1305), nor is a
 * reference scope, which is owned elsewhere. `tomatio/team_rule_scope`
 * keeps a scope out (an encrypted scope, when those exist).
 *
 * #1334: a team member can be read only on a team project. Their level
 * on each project is kept in the user meta META_LEVELS (project id =>
 * read or write), and a person's own default in META_LEVEL (read, for
 * people added while the brain's OPTION_NEW_LEVEL says so). The rule
 * reads the level every time it grants, so joining, a role change, a new
 * shared scope, a restore or private to team never gives a read-only
 * member write again. Their agents follow them: an agent never writes
 * where its person only reads. Read only only ever narrows: nobody,
 * agent or account, gains write from it.
 */
final class Visibility {

	public const TEAM    = 'team';
	public const PRIVATE = 'private';

	public const ALL = [ self::TEAM, self::PRIVATE ];

	/** User meta: the grants the rule made, {read: int[], write: int[]} scope ids. */
	public const META_RULE = 'ab_team_scopes';

	/** User meta: when the person was handed over (unix time). They are off the team until given access again. */
	public const META_LEFT = 'ab_left_team';

	/** '1' when administrators are on every private project. */
	public const OPTION_ADMINS = 'tomatio_projects_admins_on_private';

	/** User meta (#1334): a person's level on team projects, {project id: read|write}. */
	public const META_LEVELS = 'ab_team_levels';

	/** User meta (#1334): 'read' when a person reads only on every team project they have no level for. */
	public const META_LEVEL = 'ab_team_level';

	/** #1334: what people added to the brain from now on get on team projects, read or write (the default). */
	public const OPTION_NEW_LEVEL = 'tomatio_projects_new_member_level';

	public const READ  = 'read';
	public const WRITE = 'write';

	/** Ids of the projects made before visibility existed, until an administrator has chosen. */
	public const OPTION_PENDING = 'tomatio_projects_visibility_pending';

	/** @var array<int, int[]> delete_user: the agents of the person being deleted. */
	private static array $orphans = [];

	public static function register(): void {
		// After DefaultScope (25), so a new person's own grants are in place.
		foreach ( [ 'user_register', 'set_user_role', 'add_user_role', 'remove_user_role' ] as $hook ) {
			add_action( $hook, [ self::class, 'onUserChanged' ], 26, 1 );
		}
		add_action( Hooks::PREFIX . 'handed_over', [ self::class, 'onHandedOver' ], 10, 1 );
		add_action( Hooks::PREFIX . 'scope_granted', [ self::class, 'onScopeGranted' ], 10, 4 );
		add_action( 'delete_user', [ self::class, 'beforeUserDeleted' ], 10, 1 );
		add_action( 'deleted_user', [ self::class, 'afterUserDeleted' ], 10, 1 );
		add_action( 'delete_' . Scopes::TAXONOMY, [ self::class, 'forgetScope' ], 10, 1 );
		// Before onUserChanged (26) on user_register; the role was set (and the rule ran) just before.
		add_action( 'user_register', [ self::class, 'onRegistered' ], 25, 1 );
	}

	public static function valid( string $visibility ): bool {
		return in_array( $visibility, self::ALL, true );
	}

	public static function label( string $visibility ): string {
		return $visibility === self::TEAM ? __( 'Team', 'tomatio' ) : __( 'Private', 'tomatio' );
	}

	public static function adminsOnPrivate(): bool {
		return get_option( self::OPTION_ADMINS, '' ) === '1';
	}

	/* ------------------------------------------------------------------ */
	/* Who the team is                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * The roles that make a person a team member.
	 *
	 * @return string[]
	 */
	public static function teamRoles(): array {
		$roles = Hooks::filter( 'team_roles', [ 'administrator', Capabilities::ROLE_CURATOR ] );

		return array_values( array_filter( is_array( $roles ) ? $roles : [], 'is_string' ) );
	}

	/** A person on the team: a team role, and not an agent, a guest or someone handed over. */
	public static function isTeamPerson( int $userId ): bool {
		$user = $userId > 0 ? get_userdata( $userId ) : false;
		if ( ! $user instanceof \WP_User ) {
			return false;
		}
		$roles = (array) $user->roles;
		if ( in_array( Capabilities::ROLE_AGENT, $roles, true ) || Gate::isGuest( $userId ) ) {
			return false;
		}
		if ( (int) get_user_meta( $userId, self::META_LEFT, true ) > 0 ) {
			return false;
		}

		return array_intersect( $roles, self::teamRoles() ) !== [];
	}

	/**
	 * Everyone on the team, by name.
	 *
	 * @return int[]
	 */
	public static function people(): array {
		$roles = self::teamRoles();
		if ( $roles === [] ) {
			return [];
		}
		$ids = get_users( [ 'role__in' => $roles, 'fields' => 'ID', 'orderby' => 'display_name', 'number' => 2000 ] );

		return array_values( array_filter( array_map( 'intval', (array) $ids ), [ self::class, 'isTeamPerson' ] ) );
	}

	/**
	 * The agents $personId issued. Read fresh each time: an agent made in
	 * this request counts.
	 *
	 * @return int[]
	 */
	public static function agentsOf( int $personId ): array {
		if ( $personId <= 0 ) {
			return [];
		}
		$ids = get_users( [
			'role'        => Capabilities::ROLE_AGENT,
			'meta_key'    => AgentMeta::ISSUED_BY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- on a change to a project or a person, not on a read.
			'meta_value'  => (string) $personId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			'fields'      => 'ID',
			'number'      => 1000,
			'count_total' => false,
		] );

		return array_values( array_filter( array_map( 'intval', (array) $ids ), static fn ( int $id ): bool => $id !== $personId ) );
	}

	/** The person an account stands for: itself, or for an agent whoever issued it (0 for none). */
	public static function personBehind( int $userId ): int {
		$user = $userId > 0 ? get_userdata( $userId ) : false;
		if ( ! $user instanceof \WP_User ) {
			return 0;
		}
		if ( ! in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			return $userId;
		}
		$issuer = (int) get_user_meta( $userId, AgentMeta::ISSUED_BY, true );

		return $issuer !== $userId ? max( 0, $issuer ) : 0;
	}

	/**
	 * Whether the rule puts $userId on a project with this visibility.
	 *
	 * @param array<string, mixed> $project A Projects::get() row (only its visibility is read).
	 */
	public static function covers( array $project, int $userId ): bool {
		$person = self::personBehind( $userId );
		if ( $person <= 0 || ! self::isTeamPerson( $person ) ) {
			return false;
		}
		if ( $person !== $userId && ! (bool) Hooks::filter( 'team_rule_agents', true, $userId, $person ) ) {
			return false;
		}
		if ( ( $project['visibility'] ?? self::PRIVATE ) === self::TEAM ) {
			return true;
		}
		$behind = get_userdata( $person );

		return self::adminsOnPrivate() && $behind instanceof \WP_User && in_array( 'administrator', (array) $behind->roles, true );
	}

	/**
	 * Everyone the rule puts on a project with this visibility: people
	 * first, each followed by their agents.
	 *
	 * @param array<string, mixed> $project
	 * @return int[]
	 */
	public static function audience( array $project ): array {
		$out = [];
		foreach ( self::people() as $personId ) {
			if ( ! self::covers( $project, $personId ) ) {
				continue;
			}
			$out[] = $personId;
			foreach ( self::agentsOf( $personId ) as $agentId ) {
				if ( self::covers( $project, $agentId ) ) {
					$out[] = $agentId;
				}
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * The scopes of a project the rule grants: its shared scopes of the
	 * shared kind. Never a private or a reference scope.
	 *
	 * @return int[]
	 */
	public static function ruleScopes( int $projectId ): array {
		$out = [];
		foreach ( Projects::scopes( $projectId, Projects::ROLE_SHARED ) as $link ) {
			if ( self::ruleScope( $link['scope_id'] ) ) {
				$out[] = $link['scope_id'];
			}
		}

		return $out;
	}

	private static function ruleScope( int $scopeId ): bool {
		return ScopeKind::exists( $scopeId ) && ScopeKind::of( $scopeId ) === ScopeKind::SHARED && (bool) Hooks::filter( 'team_rule_scope', true, $scopeId );
	}

	/* ------------------------------------------------------------------ */
	/* Read or write (#1334)                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * What the rule gives $userId on a project: read, or read and write.
	 * An observer agent only reads; any other agent has its person's level.
	 */
	public static function level( int $projectId, int $userId ): string {
		if ( self::readOnly( $userId ) ) {
			return self::READ;
		}
		$person = self::personBehind( $userId );
		if ( $person <= 0 ) {
			return self::WRITE;
		}
		$levels = self::levels( $person );
		if ( $projectId > 0 && isset( $levels[ $projectId ] ) ) {
			return $levels[ $projectId ];
		}

		return (string) get_user_meta( $person, self::META_LEVEL, true ) === self::READ ? self::READ : self::WRITE;
	}

	/**
	 * The levels set for a person on single projects.
	 *
	 * @return array<int, string> project id => read|write
	 */
	public static function levels( int $personId ): array {
		$raw = $personId > 0 ? get_user_meta( $personId, self::META_LEVELS, true ) : [];
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $projectId => $level ) {
			if ( (int) $projectId > 0 && in_array( $level, [ self::READ, self::WRITE ], true ) ) {
				$out[ (int) $projectId ] = $level;
			}
		}

		return $out;
	}

	/** What people added to the brain from now on get on team projects. */
	public static function newMemberLevel(): string {
		return get_option( self::OPTION_NEW_LEVEL, self::WRITE ) === self::READ ? self::READ : self::WRITE;
	}

	/**
	 * The setting for people added to the brain from now on. People already
	 * on it keep their level.
	 */
	public static function setNewMemberLevel( int $actorId, string $level ): void {
		$level = $level === self::READ ? self::READ : self::WRITE;
		if ( $level === self::newMemberLevel() ) {
			return;
		}
		update_option( self::OPTION_NEW_LEVEL, $level, false );
		Hooks::action( 'audit', [
			'actor_id'    => max( 0, $actorId ),
			'event'       => 'project_new_member_level',
			'status'      => 'ok',
			'object_type' => 'option',
			'object_id'   => self::OPTION_NEW_LEVEL,
			'meta'        => [ 'level' => $level ],
		] );
	}

	/**
	 * Make a person read only on a project, or let them write again, and
	 * bring what the rule gave them and their agents in line: read only
	 * takes back the write the rule gave; write gives it, if the rule puts
	 * them on the project. Access given by hand is left as it is (setAccess
	 * takes back a written-by-hand grant itself).
	 *
	 * @return array{granted:array<int, array{user_id:int, scope_id:int, list:string}>, revoked:array<int, array{user_id:int, scope_id:int, list:string}>}
	 */
	public static function setLevel( int $projectId, int $personId, string $level ): array {
		$level  = $level === self::READ ? self::READ : self::WRITE;
		$levels = self::levels( $personId );
		if ( ( $levels[ $projectId ] ?? '' ) !== $level ) {
			$levels[ $projectId ] = $level;
			update_user_meta( $personId, self::META_LEVELS, $levels );
		}
		$granted = [];
		$revoked = [];
		$project = Projects::get( $projectId );
		foreach ( array_merge( [ $personId ], self::agentsOf( $personId ) ) as $userId ) {
			$revoked = array_merge( $revoked, self::prune( $userId ) );
			if ( $project === null || $project['status'] !== Projects::STATUS_ACTIVE || ! self::covers( $project, $userId ) ) {
				continue;
			}
			foreach ( self::ruleScopes( $projectId ) as $scopeId ) {
				$granted = array_merge( $granted, self::give( $userId, $scopeId, $projectId ) );
			}
		}

		return [ 'granted' => $granted, 'revoked' => $revoked ];
	}

	/**
	 * Record that a person reads only on a project, and change no grant:
	 * a restore brings the grants back as they were archived.
	 */
	public static function markReadOnly( int $projectId, int $personId ): void {
		$levels = self::levels( $personId );
		if ( $projectId > 0 && $personId > 0 && ( $levels[ $projectId ] ?? '' ) !== self::READ ) {
			$levels[ $projectId ] = self::READ;
			update_user_meta( $personId, self::META_LEVELS, $levels );
		}
	}

	/**
	 * user_register: someone added while the brain's setting says read only
	 * reads only on team projects (an administrator can let them write, one
	 * project at a time). The role was set just before, so the rule may
	 * have given write already: that is taken back.
	 *
	 * @param mixed $userId
	 */
	public static function onRegistered( $userId ): void {
		$userId = is_numeric( $userId ) ? (int) $userId : 0;
		if ( $userId <= 0 || self::newMemberLevel() !== self::READ || ! self::isTeamPerson( $userId ) ) {
			return;
		}
		update_user_meta( $userId, self::META_LEVEL, self::READ );
		self::prune( $userId );
	}

	/* ------------------------------------------------------------------ */
	/* Granting and taking back                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Give everyone the rule puts on an active project its shared scopes.
	 * Nothing for an archived project (it takes no new access) or a private
	 * one whose brain keeps administrators out.
	 *
	 * @return array<int, array{user_id:int, scope_id:int, list:string}> The grants made.
	 */
	public static function open( int $projectId ): array {
		$project = Projects::get( $projectId );
		if ( $project === null || $project['status'] !== Projects::STATUS_ACTIVE ) {
			return [];
		}
		$scopes = self::ruleScopes( $projectId );
		$out    = [];
		foreach ( $scopes === [] ? [] : self::audience( $project ) as $userId ) {
			foreach ( $scopes as $scopeId ) {
				$out = array_merge( $out, self::give( $userId, $scopeId, $projectId ) );
			}
		}

		return $out;
	}

	/**
	 * A person joined the team: they, and the agents they issued, get every
	 * active project the rule puts them on.
	 *
	 * @return array<int, array{user_id:int, scope_id:int, list:string}>
	 */
	public static function join( int $personId ): array {
		if ( ! self::isTeamPerson( $personId ) || ! self::ready() ) {
			return [];
		}
		$out = [];
		foreach ( Projects::all() as $project ) {
			foreach ( array_merge( [ $personId ], self::agentsOf( $personId ) ) as $userId ) {
				if ( ! self::covers( $project, $userId ) ) {
					continue;
				}
				foreach ( self::ruleScopes( (int) $project['id'] ) as $scopeId ) {
					$out = array_merge( $out, self::give( $userId, $scopeId, (int) $project['id'] ) );
				}
			}
		}

		return $out;
	}

	/**
	 * Take back what the rule gave $userId and no longer does: they left
	 * the team, their person did, the project went private, or (write
	 * only) they read only on it now (#1334). A recorded
	 * scope that is in no project any more only loses its record (taking a
	 * scope out of a project keeps its grants).
	 *
	 * @return array<int, array{user_id:int, scope_id:int, list:string}> The grants revoked.
	 */
	public static function prune( int $userId ): array {
		$out    = [];
		$scopes = new Scopes();
		foreach ( self::recorded( $userId ) as $list => $ids ) {
			foreach ( $ids as $scopeId ) {
				$project = self::projectOfRuleScope( $scopeId );
				if ( $project !== null && self::covers( $project, $userId ) && ( $list === 'read' || self::level( (int) $project['id'], $userId ) === self::WRITE ) ) {
					continue;
				}
				if ( $project !== null && self::holds( $scopes, $userId, $list, $scopeId ) && $scopes->revokeBySystem( $userId, $list, $scopeId ) ) {
					$out[] = [ 'user_id' => $userId, 'scope_id' => $scopeId, 'list' => $list ];
				}
				self::unrecord( $userId, $scopeId, $list );
			}
		}

		return $out;
	}

	/**
	 * Bring a project's rule grants in line with its visibility, after it
	 * changed: gives what is missing (open()) and takes back what the rule
	 * recorded for people it no longer covers. Everyone in $keep stays on
	 * the project: their grants become their own, given by hand.
	 *
	 * @param int[] $keep User ids to keep on the project.
	 * @return array{granted:array<int, array{user_id:int, scope_id:int, list:string}>, revoked:array<int, array{user_id:int, scope_id:int, list:string}>, kept:int[]}
	 */
	public static function settle( int $projectId, array $keep = [] ): array {
		$project = Projects::get( $projectId );
		if ( $project === null ) {
			return [ 'granted' => [], 'revoked' => [], 'kept' => [] ];
		}
		$keep    = array_flip( array_map( 'intval', $keep ) );
		$scopes  = new Scopes();
		$revoked = [];
		$kept    = [];
		foreach ( self::ruleScopes( $projectId ) as $scopeId ) {
			foreach ( self::holdersByRule( $scopeId ) as $userId => $lists ) {
				if ( isset( $keep[ $userId ] ) ) {
					self::unrecord( $userId, $scopeId );
					$kept[ $userId ] = true;
					continue;
				}
				if ( self::covers( $project, $userId ) ) {
					// #1334: still on it, but read only: the write the rule gave goes.
					if ( in_array( 'write', $lists, true ) && self::level( $projectId, $userId ) === self::READ ) {
						if ( self::holds( $scopes, $userId, 'write', $scopeId ) && $scopes->revokeBySystem( $userId, 'write', $scopeId ) ) {
							$revoked[] = [ 'user_id' => $userId, 'scope_id' => $scopeId, 'list' => 'write' ];
						}
						self::unrecord( $userId, $scopeId, 'write' );
					}
					continue;
				}
				// Write first: nobody is left writing a scope they cannot read.
				foreach ( [ 'write', 'read' ] as $list ) {
					if ( ! in_array( $list, $lists, true ) ) {
						continue;
					}
					if ( self::holds( $scopes, $userId, $list, $scopeId ) && $scopes->revokeBySystem( $userId, $list, $scopeId ) ) {
						$revoked[] = [ 'user_id' => $userId, 'scope_id' => $scopeId, 'list' => $list ];
					}
				}
				self::unrecord( $userId, $scopeId );
			}
		}

		return [ 'granted' => self::open( $projectId ), 'revoked' => $revoked, 'kept' => array_keys( $kept ) ];
	}

	/**
	 * Who would get access if the project had $visibility: everyone the
	 * rule would put on it who cannot read, or cannot write, one of its
	 * shared scopes yet (only read, for whoever reads only on it).
	 *
	 * @param int[]|null $scopeIds Scopes to check instead of the project's (the upgrade's dry run).
	 * @return int[]
	 */
	public static function gains( int $projectId, string $visibility, ?array $scopeIds = null ): array {
		return array_keys( self::gainsWithLevel( $projectId, $visibility, $scopeIds ) );
	}

	/**
	 * gains(), with what each would get (#1334): read, or write (read and
	 * write).
	 *
	 * @param int[]|null $scopeIds As for gains().
	 * @return array<int, string> user id => read|write
	 */
	public static function gainsWithLevel( int $projectId, string $visibility, ?array $scopeIds = null ): array {
		$scopeIds = $scopeIds !== null ? array_values( array_filter( array_map( 'intval', $scopeIds ), [ self::class, 'ruleScope' ] ) ) : self::ruleScopes( $projectId );
		if ( $scopeIds === [] ) {
			return [];
		}
		$scopes = new Scopes();
		$out    = [];
		foreach ( self::audience( [ 'visibility' => $visibility ] ) as $userId ) {
			$write = self::level( $projectId, $userId ) === self::WRITE;
			foreach ( $scopeIds as $scopeId ) {
				if ( ! $scopes->canRead( $userId, $scopeId ) || ( $write && ! $scopes->canWrite( $userId, $scopeId ) ) ) {
					$out[ $userId ] = $write ? self::WRITE : self::READ;
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Who would lose access if the project had $visibility: everyone the
	 * rule gave one of its shared scopes and would no longer cover. Access
	 * given by hand is never in this list.
	 *
	 * @return int[]
	 */
	public static function loses( int $projectId, string $visibility ): array {
		$as  = [ 'visibility' => $visibility ];
		$out = [];
		foreach ( self::ruleScopes( $projectId ) as $scopeId ) {
			foreach ( array_keys( self::holdersByRule( $scopeId ) ) as $userId ) {
				if ( ! self::covers( $as, $userId ) ) {
					$out[ $userId ] = true;
				}
			}
		}

		return array_keys( $out );
	}

	/** Whether the rule, not a person, gave $userId one of the project's shared scopes. */
	public static function byRule( int $projectId, int $userId ): bool {
		$recorded = self::recorded( $userId );
		$mine     = array_merge( $recorded['read'], $recorded['write'] );

		return $mine !== [] && array_intersect( self::ruleScopes( $projectId ), $mine ) !== [];
	}

	/**
	 * Someone gave or changed $userId's access to these scopes by hand: the
	 * rule no longer counts those grants as its own, so it never takes them
	 * back.
	 *
	 * @param int[] $scopeIds
	 */
	public static function byHand( int $userId, array $scopeIds ): void {
		foreach ( $scopeIds as $scopeId ) {
			self::unrecord( $userId, (int) $scopeId );
		}
	}

	/** A scope left its project, or was deleted: the rule forgets it. Its grants stay as they are. */
	public static function forgetScope( int $scopeId ): void {
		foreach ( array_keys( self::holdersByRule( $scopeId ) ) as $userId ) {
			self::unrecord( $userId, $scopeId );
		}
	}

	/**
	 * A scope turned out to be one person's own (the repair, #1305): take
	 * back every grant the rule made on it, except from $except.
	 *
	 * @param int[] $except
	 */
	public static function revokeScope( int $scopeId, array $except = [] ): void {
		$scopes = new Scopes();
		foreach ( self::holdersByRule( $scopeId ) as $userId => $lists ) {
			if ( ! in_array( $userId, $except, true ) ) {
				foreach ( [ 'write', 'read' ] as $list ) {
					if ( in_array( $list, $lists, true ) && self::holds( $scopes, $userId, $list, $scopeId ) ) {
						$scopes->revokeBySystem( $userId, $list, $scopeId );
					}
				}
			}
			self::unrecord( $userId, $scopeId );
		}
	}

	/**
	 * The administrators-on-private-projects setting. Turning it on gives
	 * the administrators every active private project; turning it off takes
	 * back only what the rule gave.
	 *
	 * @return array{granted:int, revoked:int}
	 */
	public static function setAdminsOnPrivate( int $actorId, bool $on ): array {
		if ( $on === self::adminsOnPrivate() ) {
			return [ 'granted' => 0, 'revoked' => 0 ];
		}
		update_option( self::OPTION_ADMINS, $on ? '1' : '0', false );
		$granted = 0;
		$revoked = 0;
		foreach ( Projects::all( true ) as $project ) {
			if ( $project['visibility'] !== self::PRIVATE ) {
				continue;
			}
			$result   = self::settle( (int) $project['id'] );
			$granted += count( $result['granted'] );
			$revoked += count( $result['revoked'] );
		}
		Hooks::action( 'audit', [
			'actor_id'    => max( 0, $actorId ),
			'event'       => 'project_admins_on_private',
			'status'      => 'ok',
			'object_type' => 'option',
			'object_id'   => self::OPTION_ADMINS,
			'meta'        => [ 'on' => $on, 'granted' => $granted, 'revoked' => $revoked ],
		] );

		return [ 'granted' => $granted, 'revoked' => $revoked ];
	}

	/* ------------------------------------------------------------------ */
	/* Projects made before visibility                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Migration: the projects that exist now were made when access was only
	 * ever given by hand. They stay private (nobody's access changes) and
	 * are listed for an administrator to choose. Runs once: a second run
	 * finds the option and leaves it.
	 */
	public static function markExisting(): void {
		if ( get_option( self::OPTION_PENDING, null ) !== null ) {
			return;
		}
		add_option( self::OPTION_PENDING, array_map( static fn ( array $row ): int => (int) $row['id'], Repository::all() ), '', false );
	}

	/**
	 * The projects still waiting for that choice.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function pending(): array {
		$ids = get_option( self::OPTION_PENDING, [] );
		$out = [];
		foreach ( array_map( 'intval', is_array( $ids ) ? $ids : [] ) as $id ) {
			$project = Projects::get( $id );
			if ( $project !== null && $project['visibility'] === self::PRIVATE ) {
				$out[] = $project;
			}
		}

		return $out;
	}

	/**
	 * The choice was made for these projects.
	 *
	 * @param int[] $projectIds
	 */
	public static function decided( array $projectIds ): void {
		$ids = get_option( self::OPTION_PENDING, null );
		if ( ! is_array( $ids ) ) {
			return;
		}
		$left = array_values( array_diff( array_map( 'intval', $ids ), array_map( 'intval', $projectIds ) ) );
		if ( count( $left ) !== count( $ids ) ) {
			update_option( self::OPTION_PENDING, $left, false );
		}
	}

	/**
	 * What to suggest for scopes that are, or would be, a project's shared
	 * scopes: private when one person and their own agents are all that
	 * hold one of them while the team has more people, or when a name
	 * sounds private; else team. A suggestion only: an administrator
	 * chooses.
	 *
	 * @param int[]                                                                                                                                     $scopeIds
	 * @param string[]                                                                                                                                  $names  The project's and the scopes' names.
	 * @param array{readers:array<int, int[]>, writers:array<int, int[]>, held:array<int, array{read:int[], write:int[]}>, people:array<int, true>, issuer:array<int, int>}|null $grants From ScopeKind::grants().
	 * @return array{visibility:string, sole:int, hint:bool}
	 */
	public static function suggest( array $scopeIds, array $names, ?array $grants = null ): array {
		$grants ??= ScopeKind::grants();
		$several  = count( self::people() ) > 1;
		$sole     = 0;
		foreach ( $scopeIds as $scopeId ) {
			$holder = ScopeKind::soleHolder( (int) $scopeId, $grants );
			if ( $holder > 0 ) {
				$sole = $holder;
				break;
			}
		}
		$hint = false;
		foreach ( $names as $name ) {
			$hint = $hint || ScopeKind::nameHint( (string) $name );
		}

		return [ 'visibility' => ( $several && $sole > 0 ) || $hint ? self::PRIVATE : self::TEAM, 'sole' => $several ? $sole : 0, 'hint' => $hint ];
	}

	/**
	 * suggest() for an existing project.
	 *
	 * @param array<string, mixed> $project
	 * @return array{visibility:string, sole:int, hint:bool}
	 */
	public static function suggestFor( array $project ): array {
		$scopeIds = Projects::scopeIds( (int) $project['id'], Projects::ROLE_SHARED );
		$names    = [ (string) $project['name'] ];
		foreach ( $scopeIds as $scopeId ) {
			$term = get_term( $scopeId, Scopes::TAXONOMY );
			if ( $term instanceof \WP_Term ) {
				$names[] = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}

		return self::suggest( $scopeIds, $names );
	}

	/* ------------------------------------------------------------------ */
	/* Hooks                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * user_register, set_user_role, add_user_role, remove_user_role: a
	 * person who is on the team now gets its projects; one who is not loses
	 * what the rule gave them, and so do the agents they issued.
	 *
	 * @param mixed $userId
	 */
	public static function onUserChanged( $userId ): void {
		$userId = is_numeric( $userId ) ? (int) $userId : 0;
		$user   = $userId > 0 ? get_userdata( $userId ) : false;
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		if ( in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			self::prune( $userId );

			return;
		}
		self::join( $userId );
		foreach ( array_merge( [ $userId ], self::agentsOf( $userId ) ) as $id ) {
			self::prune( $id );
		}
	}

	/**
	 * `tomatio/handed_over`: a person who was handed over is off the team,
	 * though their account keeps its role. Their agents lose what the rule
	 * gave them unless they moved to someone on the team.
	 *
	 * @param mixed $leaverId
	 */
	public static function onHandedOver( $leaverId ): void {
		$leaverId = is_numeric( $leaverId ) ? (int) $leaverId : 0;
		$user     = $leaverId > 0 ? get_userdata( $leaverId ) : false;
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		if ( ! in_array( Capabilities::ROLE_AGENT, (array) $user->roles, true ) ) {
			update_user_meta( $leaverId, self::META_LEFT, (string) time() );
		}
		foreach ( array_merge( [ $leaverId ], self::agentsOf( $leaverId ) ) as $id ) {
			self::prune( $id );
		}
	}

	/**
	 * `tomatio/scope_granted`: a curator giving a handed-over person a
	 * scope again brings them back on the team.
	 *
	 * @param mixed $targetId
	 * @param mixed $list
	 * @param mixed $scopeId
	 * @param mixed $actorId
	 */
	public static function onScopeGranted( $targetId, $list = '', $scopeId = 0, $actorId = 0 ): void {
		unset( $list, $scopeId );
		$targetId = is_numeric( $targetId ) ? (int) $targetId : 0;
		if ( ! is_numeric( $actorId ) || (int) $actorId <= 0 || $targetId <= 0 || (int) get_user_meta( $targetId, self::META_LEFT, true ) <= 0 ) {
			return;
		}
		delete_user_meta( $targetId, self::META_LEFT );
		self::join( $targetId );
	}

	/** @param mixed $userId */
	public static function beforeUserDeleted( $userId ): void {
		$userId = is_numeric( $userId ) ? (int) $userId : 0;
		if ( $userId > 0 ) {
			self::$orphans[ $userId ] = self::agentsOf( $userId );
		}
	}

	/** @param mixed $userId */
	public static function afterUserDeleted( $userId ): void {
		$userId = is_numeric( $userId ) ? (int) $userId : 0;
		foreach ( self::$orphans[ $userId ] ?? [] as $agentId ) {
			self::prune( $agentId );
		}
		unset( self::$orphans[ $userId ] );
	}

	/* ------------------------------------------------------------------ */
	/* Internals                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * The lists of $scopeId $userId is missing, granted and recorded. An
	 * observer agent only ever reads, and so does whoever reads only on the
	 * project (#1334).
	 *
	 * @return array<int, array{user_id:int, scope_id:int, list:string}>
	 */
	private static function give( int $userId, int $scopeId, int $projectId ): array {
		$scopes = new Scopes();
		$out    = [];
		foreach ( self::level( $projectId, $userId ) === self::READ ? [ 'read' ] : [ 'read', 'write' ] as $list ) {
			if ( self::holds( $scopes, $userId, $list, $scopeId ) ) {
				continue;
			}
			if ( $scopes->grantBySystem( $userId, $list, $scopeId ) ) {
				self::record( $userId, $scopeId, $list );
				$out[] = [ 'user_id' => $userId, 'scope_id' => $scopeId, 'list' => $list ];
			}
		}

		return $out;
	}

	/**
	 * Whether the projects table is there: a person can be added in the
	 * request that installs the plugin, before its tables are made.
	 */
	private static function ready(): bool {
		global $wpdb;
		static $ready = false;
		if ( ! $ready ) {
			$table  = Repository::projects();
			$silent = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Db::table(); no caller-controlled values.
			$ready = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) !== null;
			$wpdb->suppress_errors( $silent );
		}

		return $ready;
	}

	private static function holds( Scopes $scopes, int $userId, string $list, int $scopeId ): bool {
		return $list === 'read' ? $scopes->canRead( $userId, $scopeId ) : $scopes->canWrite( $userId, $scopeId );
	}

	private static function readOnly( int $userId ): bool {
		return (string) get_user_meta( $userId, AgentMeta::CLASS_NAME, true ) === AgentMeta::CLASS_OBSERVER;
	}

	/**
	 * The project a scope is a shared scope of, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function projectOfRuleScope( int $scopeId ): ?array {
		foreach ( Repository::linksOfScope( $scopeId ) as $link ) {
			if ( $link['role'] === Projects::ROLE_SHARED ) {
				return self::ruleScope( $scopeId ) ? Projects::get( $link['project_id'] ) : null;
			}
		}

		return null;
	}

	/**
	 * What the rule gave $userId.
	 *
	 * @return array{read:int[], write:int[]}
	 */
	public static function recorded( int $userId ): array {
		$raw = $userId > 0 ? get_user_meta( $userId, self::META_RULE, true ) : [];
		$out = [ 'read' => [], 'write' => [] ];
		foreach ( array_keys( $out ) as $list ) {
			foreach ( is_array( $raw ) && is_array( $raw[ $list ] ?? null ) ? $raw[ $list ] : [] as $id ) {
				if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) {
					$out[ $list ][] = (int) $id;
				}
			}
			$out[ $list ] = array_values( array_unique( $out[ $list ] ) );
		}

		return $out;
	}

	private static function record( int $userId, int $scopeId, string $list ): void {
		$recorded = self::recorded( $userId );
		if ( ! in_array( $scopeId, $recorded[ $list ], true ) ) {
			$recorded[ $list ][] = $scopeId;
			update_user_meta( $userId, self::META_RULE, $recorded );
		}
	}

	private static function unrecord( int $userId, int $scopeId, ?string $list = null ): void {
		$recorded = self::recorded( $userId );
		$left     = $recorded;
		foreach ( $list === null ? [ 'read', 'write' ] : [ $list ] as $one ) {
			$left[ $one ] = array_values( array_diff( $left[ $one ], [ $scopeId ] ) );
		}
		if ( $left === $recorded ) {
			return;
		}
		if ( $left['read'] === [] && $left['write'] === [] ) {
			delete_user_meta( $userId, self::META_RULE );

			return;
		}
		update_user_meta( $userId, self::META_RULE, $left );
	}

	/**
	 * Everyone the rule gave $scopeId, with the lists it gave.
	 *
	 * @return array<int, string[]> user id => lists
	 */
	private static function holdersByRule( int $scopeId ): array {
		$ids = get_users( [
			'meta_key' => self::META_RULE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- on a change to a project, not on a read.
			'fields'   => 'ID',
			'number'   => -1,
		] );
		$out = [];
		foreach ( array_map( 'intval', (array) $ids ) as $userId ) {
			$recorded = self::recorded( $userId );
			$lists    = array_values( array_filter( [ 'read', 'write' ], static fn ( string $list ): bool => in_array( $scopeId, $recorded[ $list ], true ) ) );
			if ( $lists !== [] ) {
				$out[ $userId ] = $lists;
			}
		}

		return $out;
	}
}
