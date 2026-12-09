<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use NCU\User\Directory\IUserDirectory;
use NCU\User\Directory\NewDirectoryEntry;
use OC\Repair\Events\RepairWarningEvent;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

#[CreateTable(
	table: 'user_directory',
	columns: ['id', 'uid', 'uid_lower', 'identifier', 'identifier_lower', 'backend', 'external_id', 'external_ref', 'external_ref_hash', 'display_name', 'home', 'password', 'email'],
	description: 'Central directory of the users of all user backends',
	notes: [
		'Users of the database backend are copied from oc_users',
		'email is a copy of the settings/email user preference',
	],
)]
class Version36000Date20261208120000 extends SimpleMigrationStep {
	private const int BATCH_SIZE = 1000;

	public function __construct(
		private readonly IUserDirectory $directory,
		private readonly IDBConnection $connection,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('user_directory')) {
			return null;
		}

		$table = $schema->createTable('user_directory');
		$table->addColumn('id', Types::BIGINT, [
			'notnull' => true,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('uid', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('uid_lower', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('identifier', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('identifier_lower', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('backend', Types::STRING, [
			'notnull' => true,
			'length' => 64,
		]);
		$table->addColumn('external_id', Types::STRING, [
			'notnull' => true,
			'length' => 255,
		]);
		$table->addColumn('external_ref', Types::STRING, [
			'notnull' => false,
			'length' => 4000,
		]);
		$table->addColumn('external_ref_hash', Types::STRING, [
			'notnull' => false,
			'length' => 64,
		]);
		$table->addColumn('display_name', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('home', Types::STRING, [
			'notnull' => false,
			'length' => 4000,
		]);
		$table->addColumn('password', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->addColumn('email', Types::STRING, [
			'notnull' => false,
			'length' => 255,
		]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['uid'], 'user_dir_uid');
		$table->addIndex(['uid_lower'], 'user_dir_uid_lower');
		$table->addUniqueIndex(['identifier_lower'], 'user_dir_identifier_lower');
		$table->addUniqueIndex(['backend', 'external_id'], 'user_dir_backend_ext');
		$table->addUniqueIndex(['external_ref_hash'], 'user_dir_ext_ref_hash');
		$table->addIndex(['email'], 'user_dir_email');

		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$schema = $schemaClosure();
		if (!$schema->hasTable('users')) {
			return;
		}

		// Users only differing by case from a user copied before are copied last, so the
		// suffixed identifier they get can't take the user id of a user not copied yet
		$caseDuplicates = $this->getCaseDuplicateUids();
		$deferred = [];
		$lastUid = null;
		do {
			$rows = $this->getUsersAfter($lastUid);
			$entries = [];
			foreach ($rows as $row) {
				$uid = $row['uid'];
				$lastUid = $uid;
				if ($uid === '') {
					continue;
				}
				$entry = new NewDirectoryEntry($uid, $uid, $row['displayname'], passwordHash: $row['password']);
				$uidLower = mb_strtolower($uid);
				if ($caseDuplicates[$uidLower] ?? false) {
					$deferred[] = $entry;
				} else {
					if (array_key_exists($uidLower, $caseDuplicates)) {
						$caseDuplicates[$uidLower] = true;
					}
					$entries[] = $entry;
				}
			}
			$this->import($entries, $output);
		} while (count($rows) === self::BATCH_SIZE);
		$this->import($deferred, $output);
	}

	/**
	 * Users copied by an earlier, interrupted run of this migration are reported as
	 * conflicts with themselves and skipped
	 *
	 * @param list<NewDirectoryEntry> $entries
	 */
	private function import(array $entries, IOutput $output): void {
		if ($entries === []) {
			return;
		}

		$result = $this->directory->import('database', $entries);
		foreach ($result->getConflicts() as $externalId => $holder) {
			/** @psalm-suppress RedundantCastGivenDocblockType numeric user ids are integer keys */
			if ($holder === null || $holder->getBackendId() !== 'database' || $holder->getExternalId() !== (string)$externalId) {
				throw new \RuntimeException('User "' . $externalId . '" could not be copied to the user directory');
			}
		}
		foreach ($result->getRenamed() as $entry) {
			$warning = 'User "' . $entry->getLegacyUid() . '" only differs by case from another user and now logs in as "' . $entry->getIdentifier() . '"';
			$output->warning($warning);
			$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($warning));
		}
	}

	/**
	 * @return list<array{uid: string, displayname: ?string, password: string}>
	 */
	private function getUsersAfter(?string $lastUid): array {
		$select = $this->connection->getQueryBuilder();
		$select->select('uid', 'displayname', 'password')
			->from('users')
			->orderBy('uid', 'ASC')
			->setMaxResults(self::BATCH_SIZE);
		if ($lastUid !== null) {
			$select->where($select->expr()->gt('uid', $select->createNamedParameter($lastUid)));
		}

		$result = $select->executeQuery();
		/** @var list<array{uid: string, displayname: ?string, password: string}> $rows */
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Lowercased user ids shared by several users, which only differ by case
	 *
	 * @return array<string, bool> whether the first of these users was seen
	 */
	private function getCaseDuplicateUids(): array {
		$select = $this->connection->getQueryBuilder();
		$select->select($select->func()->lower('uid'))
			->from('users')
			->groupBy($select->func()->lower('uid'))
			->having($select->expr()->gt($select->func()->count('uid'), $select->createNamedParameter(1, IQueryBuilder::PARAM_INT)));

		$result = $select->executeQuery();
		$uidsLower = array_map(static fn (mixed $uidLower): string => mb_strtolower((string)$uidLower), $result->fetchFirstColumn());
		$result->closeCursor();
		return array_fill_keys($uidsLower, false);
	}
}
