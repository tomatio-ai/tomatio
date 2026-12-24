<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Pcp;

use AgentBrain\Core\ModuleInterface;

/**
 * The PCP address (#1492): a second MCP server at `tomatio/v1/pcp` that
 * lists only the standard tools of the Portable Context Protocol
 * (`memory_search`, `memory_read`, ...), named and shaped as its SPEC §6
 * asks. The brain's own tools stay at `tomatio/v1/mcp`, unchanged
 * (decision of 9 Dec 2026).
 *
 * Both addresses are the same brain: the same sign-in, the same grants,
 * the same scopes (PCP: partitions) and the same data. This module only
 * translates. It reads through the classes the brain's own tools use, so
 * the access list is applied in the same SQL.
 */
final class Module implements ModuleInterface {

	public function id(): string {
		return 'pcp';
	}

	public function register(): void {
		Server::registerHooks();
	}

	public function migrations(): array {
		return [];
	}

	public function activate(): void {
	}

	public function deactivate(): void {
	}
}
