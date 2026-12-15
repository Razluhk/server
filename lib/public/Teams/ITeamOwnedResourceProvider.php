<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Teams;

use OCP\AppFramework\Attribute\Implementable;

/**
 * A team resource provider with app-owned navigation and optional embedded
 * views on the Teams page.
 *
 * Register the implementation with IRegistrationContext::registerTeamResourceProvider().
 *
 * @since 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface ITeamOwnedResourceProvider extends ITeamResourceProvider {
	/**
	 * Resolve the requested team-owned resources included in this team's navigation.
	 * Only the requested resources should be resolved, and resources that no
	 * longer exist should be omitted. A resource's URL opens the app; its
	 * optional reference URL is used for embedded previews.
	 * When no reference URL is provided, the navigation URL is resolved instead.
	 *
	 * @param string $teamId ID of the team
	 * @param list<string> $resourceIds Resource IDs belonging to this provider and included in the team navigation
	 * @return list<TeamResource>
	 * @since 36.0.0
	 */
	public function getOwnedByTeam(string $teamId, array $resourceIds): array;

	/**
	 * Return the actions currently available to this user for this team.
	 *
	 * IDs must be non-empty, stable and unique within this provider.
	 * Labels must be non-empty, translated, complete menu labels.
	 *
	 * @param string $teamId ID of the team
	 * @param string $userId ID of the user requesting the actions
	 * @param bool $isAdmin Whether the user is a team administrator
	 * @param TeamFolder|null $folder The team's folder, if available
	 * @return list<array{id: string, label: string}>
	 * @since 36.0.0
	 */
	public function getCreateActions(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): array;

	/**
	 * Create a team-owned resource for the selected action.
	 *
	 * The implementation must recheck the user's permission to perform the
	 * selected action before creating the resource.
	 * Other failures must be reported by throwing an exception.
	 *
	 * @param string $actionId Provider-local ID of the selected action
	 * @param string $teamId ID of the team
	 * @param string $teamName Display name of the team
	 * @param string $userId ID of the user creating the resource
	 * @param bool $isAdmin Whether the user is a team administrator
	 * @param TeamFolder|null $folder The team's folder, if available
	 * @return TeamResource The newly created resource
	 * @throws \InvalidArgumentException If the action or its arguments are invalid
	 * @throws \OCP\Common\Exception\NotPermittedException If the user is not permitted to create the resource
	 * @since 36.0.0
	 */
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, bool $isAdmin, ?TeamFolder $folder): TeamResource;
}
