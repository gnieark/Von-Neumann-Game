<?php

declare(strict_types=1);

namespace VonNeumannGame\Database;

use PDO;

final class SchemaInitializer
{
    public const LOGBOOK_PUBLIC_INDEX = 'idx_probe_logbook_pages_public_order';
    public const LOGBOOK_PUBLIC_ORDER = ['probe_id', 'public', 'sort_order', 'created_at', 'id'];

    public function __construct(
        private readonly string $driver,
    ) {}

    public function initialize(PDO $pdo): void
    {
        foreach ($this->statements() as $statement) {
            $pdo->exec($statement);
        }
    }

    /**
     * Canonical schema of the separate Python manager database (SQLite only).
     * Never installed in the game database by initialize(). The packaged SQL is
     * also consumed by the explicit Python initializer, without PHP on the VM.
     */
    public function othersControlStatements(): array
    {
        if ($this->driver !== 'sqlite') {
            throw new \LogicException('The Others control registry requires SQLite.');
        }
        $path = dirname(__DIR__, 2) . '/scripts/others_control/others_control/manager/schema.sql';
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new \RuntimeException('Others control schema unavailable.');
        }
        return array_values(array_filter(array_map('trim', explode(';', $sql))));
    }

    /** Also used by the explicit migration; never ALTER an existing database at runtime. */
    public function schedulerConflictColumns(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255) NULL' : 'TEXT NULL';
        return ['conflict_count' => 'INTEGER NOT NULL DEFAULT 0', 'conflict_started_at' => $text, 'conflict_alerted_at' => $text];
    }

    /** New table only; existing databases apply migrate-scheduler-storage-recovery.php explicitly. */
    public function schedulerStorageRecoveryStatements(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
        $sql = "CREATE TABLE IF NOT EXISTS manny_task_recoveries (
            event_id INTEGER PRIMARY KEY, task_identity $text NOT NULL,
            transfer_public_id $text NULL, state $text NOT NULL CHECK(state IN ('executing','cleanup')),
            owner_token $text NULL, expires_at INTEGER NOT NULL,
            error_class $text NULL, created_at $text NOT NULL, updated_at $text NOT NULL,
            FOREIGN KEY(event_id) REFERENCES scheduled_events(id) ON DELETE CASCADE
        )";
        return [$this->driver === 'mysql' ? $this->withMysqlEngine($sql) : $sql];
    }

    public function transportStatements(): array
    {
        $id = $this->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $statements = [
            "CREATE TABLE IF NOT EXISTS system_accounts (
                role_name VARCHAR(48) PRIMARY KEY, player_id INTEGER NOT NULL, UNIQUE(player_id),
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE TABLE IF NOT EXISTS reliquary_transport_stays (
                id $id, delivery_id INTEGER NOT NULL, current_delivery INTEGER UNIQUE,
                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                probe_id INTEGER, started_at BIGINT, elapsed BIGINT NOT NULL DEFAULT 0,
                revision INTEGER NOT NULL DEFAULT 1, milestone INTEGER NOT NULL DEFAULT 0,
                seed VARCHAR(64) NOT NULL, triggered_at INTEGER, engaged INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY(delivery_id) REFERENCES reliquary_deliveries(id)
            )",
            "CREATE TABLE IF NOT EXISTS reliquary_transport_checks (
                stay_id INTEGER NOT NULL, milestone INTEGER NOT NULL, outcome VARCHAR(32) NOT NULL,
                roll INTEGER, original_milestone INTEGER, checked_at BIGINT NOT NULL,
                PRIMARY KEY(stay_id,milestone), FOREIGN KEY(stay_id) REFERENCES reliquary_transport_stays(id)
            )",
            "CREATE TABLE IF NOT EXISTS others_interventions (
                id $id, stay_id INTEGER NOT NULL, milestone INTEGER NOT NULL, revision INTEGER NOT NULL,
                target_key VARCHAR(96) UNIQUE, requested_at BIGINT NOT NULL, owner_id INTEGER,
                origin_sector VARCHAR(96), probes INTEGER, escorts INTEGER, fleet_public_id VARCHAR(96) UNIQUE,
                created_at BIGINT, confirmed_at BIGINT, withdrawal_at BIGINT, withdrawal_count INTEGER,
                purged_at BIGINT, failed_at BIGINT, UNIQUE(stay_id,milestone),
                FOREIGN KEY(stay_id) REFERENCES reliquary_transport_stays(id)
            )",
            "CREATE TABLE IF NOT EXISTS others_control_dispatches (
                intervention_id INTEGER PRIMARY KEY, request_key VARCHAR(80) NOT NULL UNIQUE,
                instance_url VARCHAR(255), key_id INTEGER, encrypted_key TEXT,
                state VARCHAR(24) NOT NULL, directive_id VARCHAR(128), phase VARCHAR(128),
                sent_at BIGINT, next_at BIGINT NOT NULL, lease_token VARCHAR(64), lease_until BIGINT,
                attempts INTEGER NOT NULL DEFAULT 0, last_error VARCHAR(64),
                FOREIGN KEY(intervention_id) REFERENCES others_interventions(id)
            )",
            "CREATE TABLE IF NOT EXISTS others_gone_fleets (
                public_id VARCHAR(96) PRIMARY KEY, player_id INTEGER NOT NULL, gone_at BIGINT NOT NULL
            )",
        ];
        return $this->driver === 'mysql' ? array_map($this->withMysqlEngine(...), $statements) : $statements;
    }

    public function reliquaryStatements(): array
    {
        $id = $this->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $statements = [
            "CREATE TABLE IF NOT EXISTS reliquary_deliveries (
                id $id, status VARCHAR(16) NOT NULL DEFAULT 'available',
                volunteer_id INTEGER NULL, item_uid VARCHAR(64) NULL UNIQUE,
                accepted_at VARCHAR(32) NULL, failed_at VARCHAR(32) NULL, failure_reason VARCHAR(40) NULL
            )",
            "CREATE TABLE IF NOT EXISTS reliquary_worlds (
                delivery_id INTEGER NOT NULL, world_role VARCHAR(16) NOT NULL,
                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                planet_id VARCHAR(96) NOT NULL UNIQUE,
                PRIMARY KEY(delivery_id, world_role), UNIQUE(sector_x, sector_y, sector_z),
                FOREIGN KEY(delivery_id) REFERENCES reliquary_deliveries(id)
            )",
            "CREATE TABLE IF NOT EXISTS reliquary_contacts (
                delivery_id INTEGER NOT NULL, player_id INTEGER NOT NULL, decision VARCHAR(16) NOT NULL,
                message_id INTEGER NULL UNIQUE, last_movement_id INTEGER NULL, informed_at VARCHAR(32) NULL,
                PRIMARY KEY(delivery_id, player_id),
                FOREIGN KEY(delivery_id) REFERENCES reliquary_deliveries(id)
            )",
            "CREATE TABLE IF NOT EXISTS reliquary_participants (
                delivery_id INTEGER NOT NULL, player_id INTEGER NOT NULL, mission_id INTEGER NOT NULL UNIQUE,
                first_carried_at VARCHAR(32) NULL, PRIMARY KEY(delivery_id, player_id),
                FOREIGN KEY(delivery_id) REFERENCES reliquary_deliveries(id),
                FOREIGN KEY(mission_id) REFERENCES probe_missions(id) ON DELETE CASCADE
            )",
            "CREATE TABLE IF NOT EXISTS reliquary_custody (
                id $id, delivery_id INTEGER NOT NULL, location_kind VARCHAR(24) NOT NULL,
                probe_id INTEGER NULL, player_id INTEGER NULL, created_at VARCHAR(32) NOT NULL,
                UNIQUE(delivery_id, id), FOREIGN KEY(delivery_id) REFERENCES reliquary_deliveries(id)
            )",
        ];
        return $this->driver === 'mysql' ? array_map($this->withMysqlEngine(...), $statements) : $statements;
    }

    public function messageExpectedAnswersColumn(): string
    {
        return "TEXT NOT NULL DEFAULT '[]'";
    }

    public function logbookSharingColumns(): array
    {
        $type = $this->driver === 'mysql' ? 'BOOLEAN' : 'INTEGER';
        return [
            'probe_logbook_pages' => ['public' => "$type NOT NULL DEFAULT 0"],
            'neumann_probes' => ['suspend_logbook_sharing_on_contact_loss' => "$type NOT NULL DEFAULT 1"],
        ];
    }

    public function logbookPublicIndexStatement(): string
    {
        return 'CREATE INDEX IF NOT EXISTS ' . self::LOGBOOK_PUBLIC_INDEX
            . ' ON probe_logbook_pages(' . implode(', ', self::LOGBOOK_PUBLIC_ORDER) . ')';
    }

    private function statements(): array
    {
        $id = $this->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
        $nullableText = $this->driver === 'mysql' ? 'VARCHAR(255) NULL' : 'TEXT NULL';
        $nullableUrl = $this->driver === 'mysql' ? 'VARCHAR(2048) NULL' : 'TEXT NULL';
        $caseSensitiveText = $this->driver === 'mysql' ? 'VARCHAR(255) COLLATE utf8mb4_bin' : 'TEXT';
        $decimal = $this->driver === 'mysql' ? 'DOUBLE' : 'REAL';
        $boolean = $this->driver === 'mysql' ? 'BOOLEAN NOT NULL DEFAULT FALSE' : 'INTEGER NOT NULL DEFAULT 0';
        $activeMovementColumn = $this->driver === 'mysql'
            ? ",
                active_probe_id INTEGER GENERATED ALWAYS AS (CASE WHEN status IN ('preparing','accelerating','cruising','decelerating') THEN probe_id ELSE NULL END) STORED"
            : '';
        $activeAsteroidTrajectoryColumn = $this->driver === 'mysql'
            ? ",
                active_asteroid_id VARCHAR(255) GENERATED ALWAYS AS (CASE WHEN status IN ('accelerating','coasting','crossing_sector','orbiting_black_hole') THEN asteroid_id ELSE NULL END) STORED"
            : '';

        $expectedAnswersColumn = $this->messageExpectedAnswersColumn();
        $sharing = $this->logbookSharingColumns();
        $statements = [
            "CREATE TABLE IF NOT EXISTS players (
                id $id,
                username $caseSensitiveText NOT NULL UNIQUE,
                display_name $nullableText,
                password_hash $nullableText,
                default_probe_id INTEGER NULL,
                home_sector_x INTEGER NOT NULL DEFAULT 0,
                home_sector_y INTEGER NOT NULL DEFAULT 0,
                home_sector_z INTEGER NOT NULL DEFAULT 0,
                forum_admin $boolean,
                forum_moderator $boolean,
                can_control_others $boolean,
                others_ships_destroyed INTEGER NOT NULL DEFAULT 0,
                others_motherships_destroyed INTEGER NOT NULL DEFAULT 0,
                last_game_action_at $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_players_username ON players(username)",
            "CREATE INDEX IF NOT EXISTS idx_players_default_probe_id ON players(default_probe_id)",
            "CREATE TABLE IF NOT EXISTS player_auth_methods (
                id $id,
                player_id INTEGER NOT NULL,
                provider $text NOT NULL,
                provider_user_id $nullableText,
                password_hash $nullableText,
                created_at $text NOT NULL,
                UNIQUE(provider, provider_user_id),
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_player_auth_player_id ON player_auth_methods(player_id)",
            "CREATE INDEX IF NOT EXISTS idx_player_auth_provider ON player_auth_methods(provider, provider_user_id)",
            "CREATE TABLE IF NOT EXISTS neumann_probes (
                id $id,
                player_id INTEGER NOT NULL,
                name $text NOT NULL,
                model $text NOT NULL DEFAULT 'generic',
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                velocity_c $decimal NOT NULL DEFAULT 0,
                acceleration_c_per_day $decimal NOT NULL DEFAULT 0,
                direction_x $decimal NOT NULL DEFAULT 0,
                direction_y $decimal NOT NULL DEFAULT 0,
                direction_z $decimal NOT NULL DEFAULT 0,
                status $text NOT NULL,
                integrity_percent $decimal NOT NULL DEFAULT 100,
                energy_stored $decimal NOT NULL DEFAULT 0,
                deuterium_stock $decimal NOT NULL DEFAULT 100,
                internal_clock_rate $decimal NOT NULL DEFAULT 1,
                current_task $nullableText,
                entered_current_sector_at $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                exclude_from_stats $boolean,
                suspend_logbook_sharing_on_contact_loss {$sharing['neumann_probes']['suspend_logbook_sharing_on_contact_loss']},
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_neumann_probes_player_id ON neumann_probes(player_id)",
            "CREATE INDEX IF NOT EXISTS idx_neumann_probes_sector ON neumann_probes(sector_x, sector_y, sector_z)",
            "CREATE TABLE IF NOT EXISTS mannies (
                id $id,
                uid $text NOT NULL UNIQUE,
                probe_id INTEGER NULL,
                storage_container_id INTEGER NULL,
                name $text NOT NULL,
                location_type $text NOT NULL,
                is_forgotten $boolean,
                sector_x INTEGER NULL,
                sector_y INTEGER NULL,
                sector_z INTEGER NULL,
                current_task $nullableText,
                task_started_at $nullableText,
                task_ends_at $nullableText,
                task_scheduled_event_id INTEGER NULL,
                reserved_cargo_type $nullableText,
                reserved_cargo_space $decimal NOT NULL DEFAULT 0,
                reserved_storage_container_id INTEGER NULL,
                cargo_deuterium $decimal NOT NULL DEFAULT 0,
                cargo_metals $decimal NOT NULL DEFAULT 0,
                cargo_ice $decimal NOT NULL DEFAULT 0,
                cargo_organic_compounds $decimal NOT NULL DEFAULT 0,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                UNIQUE(probe_id, name),
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_mannies_probe_id ON mannies(probe_id)",
            "CREATE INDEX IF NOT EXISTS idx_mannies_uid ON mannies(uid)",
            "CREATE INDEX IF NOT EXISTS idx_mannies_sector ON mannies(sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_mannies_storage_container_id ON mannies(storage_container_id)",
            "CREATE INDEX IF NOT EXISTS idx_mannies_task_scheduled_event_id ON mannies(task_scheduled_event_id)",
            "CREATE TABLE IF NOT EXISTS probe_items (
                id $id,
                uid $text NOT NULL UNIQUE,
                probe_id INTEGER NOT NULL,
                storage_container_id INTEGER NULL,
                type $text NOT NULL,
                name $text NOT NULL,
                container_space $decimal NOT NULL,
                reserved_transfer_id INTEGER NULL,
                recipe $nullableText,
                crafting_run_id $nullableText,
                crafted_by_manny_id $nullableText,
                crafted_by_manny_name $nullableText,
                crafted_at $nullableText,
                fabricator $nullableText,
                capacity_bonus $decimal NOT NULL DEFAULT 0,
                restored_detached_container_source_uid $nullableText,
                audit_metadata_json TEXT NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_items_probe_id ON probe_items(probe_id)",
            "CREATE INDEX IF NOT EXISTS idx_probe_items_uid ON probe_items(uid)",
            "CREATE INDEX IF NOT EXISTS idx_probe_items_restored_source ON probe_items(probe_id, restored_detached_container_source_uid)",
            "CREATE INDEX IF NOT EXISTS idx_probe_items_storage_container_id ON probe_items(storage_container_id)",
            "CREATE TABLE IF NOT EXISTS probe_improvement_blueprints (
                id $id,
                player_id INTEGER NOT NULL,
                improvement $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                UNIQUE(player_id, improvement),
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_improvement_blueprints_player_id ON probe_improvement_blueprints(player_id)",
            "CREATE TABLE IF NOT EXISTS probe_improvement_installations (
                id $id,
                probe_id INTEGER NOT NULL,
                improvement $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                UNIQUE(probe_id, improvement),
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_improvement_installations_probe_id ON probe_improvement_installations(probe_id)",
            "CREATE TABLE IF NOT EXISTS storage_containers (
                id $id,
                uid $text NOT NULL,
                probe_id INTEGER NOT NULL,
                kind $text NOT NULL,
                label $text NOT NULL,
                sort_order INTEGER NOT NULL,
                capacity $decimal NOT NULL DEFAULT 1,
                storage_version INTEGER NOT NULL DEFAULT 1,
                priority_filter_json TEXT NOT NULL,
                exclusion_filter_json TEXT NOT NULL,
                strict_exclusion_filter_json TEXT NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                UNIQUE(probe_id, uid),
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_storage_containers_probe_id ON storage_containers(probe_id)",
            "CREATE TABLE IF NOT EXISTS storage_container_resources (
                id $id,
                container_id INTEGER NOT NULL,
                resource_type $text NOT NULL,
                amount $decimal NOT NULL DEFAULT 0,
                reserved_amount $decimal NOT NULL DEFAULT 0,
                updated_at $text NOT NULL,
                UNIQUE(container_id, resource_type),
                FOREIGN KEY(container_id) REFERENCES storage_containers(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_storage_container_resources_container_id ON storage_container_resources(container_id)",
            "CREATE TABLE IF NOT EXISTS detached_storage_containers (
                object_id $text PRIMARY KEY,
                source_container_uid $text NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                mode $text NOT NULL,
                status $text NOT NULL DEFAULT 'available',
                reserved_by_manny_id INTEGER NULL,
                owner_probe_id INTEGER NOT NULL,
                owner_player_id INTEGER NOT NULL,
                origin_probe_id INTEGER NULL,
                target_object_id $nullableText,
                name $nullableText,
                description TEXT NULL,
                container_kind $text NOT NULL,
                container_label $text NOT NULL,
                container_sort_order INTEGER NOT NULL,
                capacity $decimal NOT NULL,
                storage_version INTEGER NOT NULL DEFAULT 1,
                capacity_unit $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_sector ON detached_storage_containers(sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_status ON detached_storage_containers(status, reserved_by_manny_id)",
            "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_source_uid ON detached_storage_containers(source_container_uid)",
            "CREATE INDEX IF NOT EXISTS idx_detached_storage_containers_target ON detached_storage_containers(sector_x, sector_y, sector_z, target_object_id)",
            "CREATE TABLE IF NOT EXISTS detached_storage_container_resources (
                container_object_id $text NOT NULL,
                resource_type $text NOT NULL,
                amount $decimal NOT NULL,
                reserved_amount $decimal NOT NULL DEFAULT 0,
                PRIMARY KEY(container_object_id, resource_type),
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
            )",
            "CREATE TABLE IF NOT EXISTS detached_storage_container_items (
                id $id,
                container_object_id $text NOT NULL,
                uid $text NOT NULL,
                type $text NOT NULL,
                name $text NOT NULL,
                container_space $decimal NOT NULL,
                reserved_transfer_id INTEGER NULL,
                created_at $text NOT NULL DEFAULT '',
                updated_at $text NOT NULL DEFAULT '',
                recipe $nullableText,
                crafting_run_id $nullableText,
                crafted_by_manny_id $nullableText,
                crafted_by_manny_name $nullableText,
                crafted_at $nullableText,
                fabricator $nullableText,
                capacity_bonus $decimal NOT NULL DEFAULT 0,
                restored_detached_container_source_uid $nullableText,
                audit_metadata_json TEXT NOT NULL,
                is_backing_item $boolean,
                UNIQUE(container_object_id, uid),
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_detached_storage_container_items_container ON detached_storage_container_items(container_object_id)",
            "CREATE TABLE IF NOT EXISTS detached_storage_container_rules (
                container_object_id $text NOT NULL,
                rule_kind $text NOT NULL,
                resource_type $text NOT NULL,
                sort_order INTEGER NOT NULL,
                PRIMARY KEY(container_object_id, rule_kind, resource_type),
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
            )",
            "CREATE TABLE IF NOT EXISTS detached_storage_container_discoveries (
                container_object_id $text NOT NULL,
                player_id INTEGER NOT NULL,
                discovered_at $text NOT NULL,
                PRIMARY KEY(container_object_id, player_id),
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
            )",
            "CREATE TABLE IF NOT EXISTS detached_storage_container_bookmarks (
                container_object_id $text NOT NULL,
                player_id INTEGER NOT NULL,
                name $text NOT NULL,
                player_name $text NOT NULL,
                created_at $text NOT NULL,
                PRIMARY KEY(container_object_id, player_id, name),
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE
            )",
            "CREATE TABLE IF NOT EXISTS probe_movements (
                id $id,
                probe_id INTEGER NOT NULL,
                origin_x INTEGER NOT NULL,
                origin_y INTEGER NOT NULL,
                origin_z INTEGER NOT NULL,
                target_x INTEGER NOT NULL,
                target_y INTEGER NOT NULL,
                target_z INTEGER NOT NULL,
                distance INTEGER NOT NULL,
                status $text NOT NULL,
                started_at $text NOT NULL,
                preparation_ends_at $text NOT NULL,
                acceleration_ends_at $text NOT NULL,
                cruise_ends_at $text NOT NULL,
                deceleration_ends_at $text NOT NULL,
                arrival_at $text NOT NULL,
                fuel_cost_deuterium $decimal NOT NULL,
                destruction_checked_at $nullableText,
                destroyed_at $nullableText,
                destruction_reason $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL$activeMovementColumn,
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_movements_probe_status ON probe_movements(probe_id, status)",
            $this->driver === 'sqlite'
                ? "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(probe_id) WHERE status IN ('preparing','accelerating','cruising','decelerating')"
                : "CREATE UNIQUE INDEX IF NOT EXISTS idx_probe_movements_one_active_per_probe ON probe_movements(active_probe_id)",
            "CREATE TABLE IF NOT EXISTS probe_messages (
                id $id,
                sender_type $text NOT NULL DEFAULT 'probe',
                sender_id $text NOT NULL,
                sender_name $nullableText,
                sender_probe_id INTEGER NULL,
                recipient_type $text NOT NULL DEFAULT 'probe',
                recipient_id $text NOT NULL,
                recipient_name $nullableText,
                recipient_probe_id INTEGER NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                body TEXT NOT NULL,
                expected_answers $expectedAnswersColumn,
                status $text NOT NULL,
                read_at $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(sender_probe_id) REFERENCES neumann_probes(id),
                FOREIGN KEY(recipient_probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_messages_recipient ON probe_messages(recipient_probe_id, status, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_probe_messages_sender ON probe_messages(sender_probe_id, created_at)",
            $this->driver === 'mysql'
                ? "CREATE INDEX IF NOT EXISTS idx_probe_messages_recipient_endpoint ON probe_messages(recipient_type(32), recipient_id(191), status(32), created_at(32))"
                : "CREATE INDEX IF NOT EXISTS idx_probe_messages_recipient_endpoint ON probe_messages(recipient_type, recipient_id, status, created_at)",
            $this->driver === 'mysql'
                ? "CREATE INDEX IF NOT EXISTS idx_probe_messages_sender_endpoint ON probe_messages(sender_type(32), sender_id(191), created_at(32))"
                : "CREATE INDEX IF NOT EXISTS idx_probe_messages_sender_endpoint ON probe_messages(sender_type, sender_id, created_at)",
            "CREATE TABLE IF NOT EXISTS probe_logbook_pages (
                id $id,
                probe_id INTEGER NOT NULL,
                title $text NOT NULL,
                content TEXT NOT NULL,
                sort_order INTEGER NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                public {$sharing['probe_logbook_pages']['public']},
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_logbook_pages_probe_order ON probe_logbook_pages(probe_id, sort_order, id)",
            $this->logbookPublicIndexStatement(),
            "CREATE TABLE IF NOT EXISTS probe_missions (
                id $id,
                uid $text NOT NULL UNIQUE,
                player_id INTEGER NOT NULL,
                type $text NOT NULL,
                title $text NOT NULL,
                description TEXT NULL,
                status $text NOT NULL,
                step_order $text NOT NULL,
                metadata_json TEXT NOT NULL,
                created_by_event_json TEXT NULL,
                started_at $text NOT NULL,
                completed_at $nullableText,
                failed_at $nullableText,
                abandoned_at $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_missions_player_status ON probe_missions(player_id, status, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_probe_missions_uid ON probe_missions(uid)",
            "CREATE TABLE IF NOT EXISTS probe_mission_steps (
                id $id,
                uid $text NOT NULL UNIQUE,
                mission_id INTEGER NOT NULL,
                sort_order INTEGER NOT NULL,
                title $text NOT NULL,
                description TEXT NULL,
                status $text NOT NULL,
                metadata_json TEXT NOT NULL,
                completed_at $nullableText,
                failed_at $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(mission_id) REFERENCES probe_missions(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_mission_steps_mission_order ON probe_mission_steps(mission_id, sort_order, id)",
            "CREATE INDEX IF NOT EXISTS idx_probe_mission_steps_uid ON probe_mission_steps(uid)",
            "CREATE TABLE IF NOT EXISTS probe_damage_warnings (
                id $id,
                probe_id INTEGER NOT NULL,
                movement_id INTEGER NULL,
                type $text NOT NULL,
                status $text NOT NULL,
                phase $text NOT NULL,
                scheduled_at $text NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                container_id $text NOT NULL,
                container_label $text NOT NULL,
                object_id $text NOT NULL,
                risk_percent $decimal NOT NULL,
                additional_container_count INTEGER NOT NULL,
                message TEXT NOT NULL,
                illustration_image_url $nullableUrl,
                read_at $nullableText,
                resolved_at $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id),
                FOREIGN KEY(movement_id) REFERENCES probe_movements(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_probe_damage_warnings_probe_status ON probe_damage_warnings(probe_id, status, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_probe_damage_warnings_movement ON probe_damage_warnings(movement_id)",
            "CREATE TABLE IF NOT EXISTS asteroid_trajectories (
                id $id,
                uid $text NOT NULL UNIQUE,
                asteroid_id $text NOT NULL,
                mode $text NOT NULL,
                status $text NOT NULL,
                origin_sector_x INTEGER NOT NULL,
                origin_sector_y INTEGER NOT NULL,
                origin_sector_z INTEGER NOT NULL,
                current_sector_x INTEGER NOT NULL,
                current_sector_y INTEGER NOT NULL,
                current_sector_z INTEGER NOT NULL,
                direction_x INTEGER NULL,
                direction_y INTEGER NULL,
                direction_z INTEGER NULL,
                launcher_probe_id INTEGER NULL,
                target_object_id $nullableText,
                target_probe_id INTEGER NULL,
                target_speed_c $decimal NULL,
                asteroid_mass_earth $decimal NOT NULL,
                star_mass_solar $decimal NULL,
                acceleration_started_at $nullableText,
                acceleration_ends_at $nullableText,
                revolution_duration_seconds INTEGER NULL,
                planned_revolutions INTEGER NULL,
                next_transition_at $text NOT NULL,
                sectors_crossed INTEGER NOT NULL DEFAULT 0,
                capture_penalty_steps INTEGER NOT NULL DEFAULT 0,
                missile_hits INTEGER NOT NULL DEFAULT 0,
                maximum_sector_crossings INTEGER NOT NULL,
                result $nullableText,
                failure_reason $nullableText,
                asteroid_snapshot_json TEXT NOT NULL,
                attachments_snapshot_json TEXT NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
                $activeAsteroidTrajectoryColumn
            )",
            "CREATE INDEX IF NOT EXISTS idx_asteroid_trajectories_status_due ON asteroid_trajectories(status, next_transition_at)",
            "CREATE INDEX IF NOT EXISTS idx_asteroid_trajectories_sector ON asteroid_trajectories(current_sector_x, current_sector_y, current_sector_z)",
            $this->driver === 'sqlite'
                ? "CREATE UNIQUE INDEX IF NOT EXISTS idx_asteroid_trajectories_one_active_per_asteroid
                   ON asteroid_trajectories(asteroid_id)
                   WHERE status IN ('accelerating','coasting','crossing_sector','orbiting_black_hole')"
                : "CREATE UNIQUE INDEX IF NOT EXISTS idx_asteroid_trajectories_one_active_per_asteroid ON asteroid_trajectories(active_asteroid_id)",
            "CREATE TABLE IF NOT EXISTS scheduled_events (
                id $id,
                type $text NOT NULL,
                entity_type $text NOT NULL,
                entity_id INTEGER NOT NULL,
                run_at $text NOT NULL,
                status $text NOT NULL,
                payload_json TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                conflict_count INTEGER NOT NULL DEFAULT 0,
                conflict_started_at $nullableText,
                conflict_alerted_at $nullableText,
                locked_at $nullableText,
                locked_by $nullableText,
                processed_at $nullableText,
                last_error TEXT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_scheduled_events_due ON scheduled_events(status, run_at)",
            "CREATE INDEX IF NOT EXISTS idx_scheduled_events_entity ON scheduled_events(entity_type, entity_id)",
            "CREATE TABLE IF NOT EXISTS manny_tasks (
                id $id,
                manny_id INTEGER NOT NULL UNIQUE,
                scheduled_event_id INTEGER NOT NULL UNIQUE,
                task_type $text NOT NULL,
                recipe $nullableText,
                crafting_run_id $nullableText,
                resource_type $nullableText,
                target_amount $decimal NULL,
                extracted_amount $decimal NULL,
                object_id $nullableText,
                target_object_id $nullableText,
                target_container_id $nullableText,
                source_container_id $nullableText,
                destination_container_id $nullableText,
                target_probe_id INTEGER NULL,
                relay_id INTEGER NULL,
                improvement $nullableText,
                result $nullableText,
                failure_reason $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(manny_id) REFERENCES mannies(id) ON DELETE CASCADE,
                FOREIGN KEY(scheduled_event_id) REFERENCES scheduled_events(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_manny_tasks_type ON manny_tasks(task_type)",
            "CREATE INDEX IF NOT EXISTS idx_manny_tasks_object ON manny_tasks(object_id)",
            "CREATE INDEX IF NOT EXISTS idx_manny_tasks_target_container ON manny_tasks(target_container_id)",
            "CREATE TABLE IF NOT EXISTS manny_task_consumed_items (
                id $id,
                manny_task_id INTEGER NOT NULL,
                sort_order INTEGER NOT NULL,
                uid $text NOT NULL,
                type $text NOT NULL,
                name $text NOT NULL,
                container_space $decimal NOT NULL,
                storage_container_id INTEGER NULL,
                metadata_json TEXT NOT NULL,
                UNIQUE(manny_task_id, sort_order),
                FOREIGN KEY(manny_task_id) REFERENCES manny_tasks(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_manny_task_consumed_items_task ON manny_task_consumed_items(manny_task_id)",
            "CREATE TABLE IF NOT EXISTS scut_networks (
                id $id,
                name $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS scut_relays (
                id $id,
                created_by_probe_id INTEGER NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                status $text NOT NULL,
                network_id INTEGER NULL,
                is_transit_beacon INTEGER NOT NULL DEFAULT 0,
                created_at $text NOT NULL,
                activated_at $nullableText,
                updated_at $text NOT NULL,
                FOREIGN KEY(network_id) REFERENCES scut_networks(id)
            )",
            "CREATE TABLE IF NOT EXISTS scut_covered_sectors (
                id $id,
                scut_network_id INTEGER NULL,
                scut_relay_id INTEGER NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                FOREIGN KEY(scut_network_id) REFERENCES scut_networks(id) ON DELETE CASCADE,
                FOREIGN KEY(scut_relay_id) REFERENCES scut_relays(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_scut_relays_sector ON scut_relays(sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_scut_relays_status_sector ON scut_relays(status, sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_scut_relays_network ON scut_relays(network_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_scut_covered_sectors_relay_sector ON scut_covered_sectors(scut_relay_id, sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_scut_covered_sectors_network_sector ON scut_covered_sectors(scut_network_id, sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_scut_covered_sectors_sector ON scut_covered_sectors(sector_x, sector_y, sector_z)",
            "CREATE TABLE IF NOT EXISTS visited_sectors (
                id $id,
                player_id INTEGER NOT NULL,
                probe_id INTEGER NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                first_visited_at $text NOT NULL,
                last_visited_at $text NOT NULL,
                visit_count INTEGER NOT NULL DEFAULT 1,
                UNIQUE(probe_id, sector_x, sector_y, sector_z),
                FOREIGN KEY(player_id) REFERENCES players(id),
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_visited_sectors_player_id ON visited_sectors(player_id)",
            "CREATE INDEX IF NOT EXISTS idx_visited_sectors_player_coords ON visited_sectors(player_id, sector_x, sector_y, sector_z)",
            "CREATE INDEX IF NOT EXISTS idx_visited_sectors_probe_id ON visited_sectors(probe_id)",
            "CREATE TABLE IF NOT EXISTS sessions (
                id $id,
                player_id INTEGER NOT NULL,
                token_hash $text NOT NULL UNIQUE,
                created_at $text NOT NULL,
                expires_at $text NOT NULL,
                last_used_at $text NOT NULL,
                remember_me $boolean,
                revoked_at $nullableText,
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_sessions_player_id ON sessions(player_id)",
            "CREATE INDEX IF NOT EXISTS idx_sessions_token_hash ON sessions(token_hash)",
            "CREATE TABLE IF NOT EXISTS api_keys (
                id $id,
                player_id INTEGER NOT NULL,
                token_hash $text NOT NULL UNIQUE,
                label $text NOT NULL,
                last_four $text NOT NULL,
                created_at $text NOT NULL,
                last_used_at $nullableText,
                revoked_at $nullableText,
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_api_keys_player_id ON api_keys(player_id)",
            "CREATE INDEX IF NOT EXISTS idx_api_keys_token_hash ON api_keys(token_hash)",
            "CREATE TABLE IF NOT EXISTS others_idempotency_keys (
                id $id,
                player_id INTEGER NOT NULL,
                idempotency_key $caseSensitiveText NOT NULL,
                request_method $text NOT NULL,
                request_path $text NOT NULL,
                request_body_hash $text NOT NULL,
                response_status INTEGER NOT NULL,
                response_body_json TEXT NOT NULL,
                action_public_id $nullableText,
                created_at $text NOT NULL,
                UNIQUE(player_id, idempotency_key),
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_idempotency_player ON others_idempotency_keys(player_id)",
            "CREATE TABLE IF NOT EXISTS others_operator_audit (
                id $id,
                player_id INTEGER NULL,
                source $text NOT NULL,
                command $text NOT NULL,
                entity_public_id $nullableText,
                outcome $text NOT NULL,
                details_json TEXT NOT NULL,
                created_at $text NOT NULL,
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_operator_audit_player_created ON others_operator_audit(player_id, created_at)",
            "CREATE TABLE IF NOT EXISTS others_alerts (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                player_id INTEGER NOT NULL,
                ship_public_id $caseSensitiveText NOT NULL,
                type $text NOT NULL,
                status $text NOT NULL,
                phase $text NOT NULL,
                event_key $caseSensitiveText NOT NULL,
                message TEXT NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                read_at $nullableText,
                UNIQUE(player_id, event_key),
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_alerts_player_status ON others_alerts(player_id, status, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_others_alerts_ship_status ON others_alerts(ship_public_id, status, created_at)",
            "CREATE TABLE IF NOT EXISTS others_fleets (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                player_id INTEGER NOT NULL,
                status $text NOT NULL DEFAULT 'active',
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                dissolved_at $nullableText,
                FOREIGN KEY(player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_fleets_player_status ON others_fleets(player_id, status, public_id)",
            "CREATE TABLE IF NOT EXISTS others_visited_sectors (
                id $id,
                fleet_id INTEGER NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                first_visited_at $text NOT NULL,
                last_visited_at $text NOT NULL,
                visit_count INTEGER NOT NULL DEFAULT 1,
                UNIQUE(fleet_id, sector_x, sector_y, sector_z),
                FOREIGN KEY(fleet_id) REFERENCES others_fleets(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_visited_sectors_fleet_last ON others_visited_sectors(fleet_id, last_visited_at, id)",
            "CREATE TABLE IF NOT EXISTS others_ships (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                fleet_id INTEGER NOT NULL,
                type $text NOT NULL,
                status $text NOT NULL DEFAULT 'inactive',
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                integrity INTEGER NOT NULL,
                max_integrity INTEGER NOT NULL,
                deuterium_stock $decimal NOT NULL DEFAULT 0,
                deuterium_capacity $decimal NOT NULL,
                deuterium_reserved $decimal NOT NULL DEFAULT 0,
                inventory_capacity $decimal NOT NULL,
                inventory_reserved $decimal NOT NULL DEFAULT 0,
                current_action_id INTEGER NULL,
                departure_engaged INTEGER NOT NULL DEFAULT 0,
                laser_next_target_at $nullableText,
                entered_sector_at $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                destroyed_at $nullableText,
                FOREIGN KEY(fleet_id) REFERENCES others_fleets(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_ships_fleet_status ON others_ships(fleet_id, status, public_id)",
            "CREATE INDEX IF NOT EXISTS idx_others_ships_sector_status ON others_ships(sector_x, sector_y, sector_z, status)",
            "CREATE INDEX IF NOT EXISTS idx_others_ships_current_action ON others_ships(current_action_id)",
            "CREATE TABLE IF NOT EXISTS others_auxiliaries (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                ship_id INTEGER NOT NULL,
                status $text NOT NULL DEFAULT 'inactive',
                location_type $text NOT NULL DEFAULT 'embarked',
                spatial_state $text NOT NULL DEFAULT 'drifting',
                sector_x INTEGER NULL,
                sector_y INTEGER NULL,
                sector_z INTEGER NULL,
                object_id $nullableText,
                current_action_id INTEGER NULL,
                cargo_deuterium $decimal NOT NULL DEFAULT 0,
                cargo_metals $decimal NOT NULL DEFAULT 0,
                cargo_ice $decimal NOT NULL DEFAULT 0,
                cargo_carbon_compounds $decimal NOT NULL DEFAULT 0,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                destroyed_at $nullableText,
                FOREIGN KEY(ship_id) REFERENCES others_ships(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_aux_ship_status ON others_auxiliaries(ship_id, status, public_id)",
            "CREATE INDEX IF NOT EXISTS idx_others_aux_sector_location ON others_auxiliaries(sector_x, sector_y, sector_z, location_type, public_id)",
            "CREATE INDEX IF NOT EXISTS idx_others_aux_current_action ON others_auxiliaries(current_action_id)",
            "CREATE TABLE IF NOT EXISTS others_inventory_resources (
                id $id,
                ship_id INTEGER NOT NULL,
                resource_type $text NOT NULL,
                amount $decimal NOT NULL DEFAULT 0,
                reserved_amount $decimal NOT NULL DEFAULT 0,
                updated_at $text NOT NULL,
                UNIQUE(ship_id, resource_type),
                FOREIGN KEY(ship_id) REFERENCES others_ships(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_inventory_resources_ship ON others_inventory_resources(ship_id)",
            "CREATE TABLE IF NOT EXISTS others_inventory_items (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                ship_id INTEGER NOT NULL,
                type $text NOT NULL,
                container_space $decimal NOT NULL,
                name $text NOT NULL DEFAULT 'Objet',
                metadata_json TEXT NOT NULL DEFAULT '{\"technology\":\"others\",\"fabricator\":\"others\"}',
                reserved_action_id INTEGER NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(ship_id) REFERENCES others_ships(id) ON DELETE CASCADE
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_inventory_items_ship_reserved ON others_inventory_items(ship_id, reserved_action_id, public_id)",
            "CREATE TABLE IF NOT EXISTS others_actions (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                fleet_id INTEGER NOT NULL,
                ship_id INTEGER NULL,
                auxiliary_id INTEGER NULL,
                type $text NOT NULL,
                status $text NOT NULL,
                actor_kind $text NOT NULL,
                actor_public_id $caseSensitiveText NOT NULL,
                payload_json TEXT NOT NULL,
                result_json TEXT NULL,
                error_json TEXT NULL,
                ends_at $nullableText,
                cancelable_until $nullableText,
                completed_at $nullableText,
                scheduled_event_id INTEGER NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(fleet_id) REFERENCES others_fleets(id),
                FOREIGN KEY(ship_id) REFERENCES others_ships(id),
                FOREIGN KEY(auxiliary_id) REFERENCES others_auxiliaries(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_actions_fleet_status ON others_actions(fleet_id, status, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_others_actions_ship_status ON others_actions(ship_id, status, created_at)",
            "CREATE INDEX IF NOT EXISTS idx_others_actions_due ON others_actions(status, ends_at)",
            "CREATE TABLE IF NOT EXISTS others_movements (
                id $id,
                action_id INTEGER NOT NULL UNIQUE,
                ship_id INTEGER NOT NULL,
                source_x INTEGER NOT NULL,
                source_y INTEGER NOT NULL,
                source_z INTEGER NOT NULL,
                target_x INTEGER NOT NULL,
                target_y INTEGER NOT NULL,
                target_z INTEGER NOT NULL,
                fuel_cost $decimal NOT NULL,
                leave_auxiliaries_behind INTEGER NOT NULL DEFAULT 0,
                phase $text NOT NULL,
                depart_at $text NOT NULL,
                arrive_at $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(action_id) REFERENCES others_actions(id),
                FOREIGN KEY(ship_id) REFERENCES others_ships(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_movements_ship_phase ON others_movements(ship_id, phase)",
            "CREATE TABLE IF NOT EXISTS others_inventory_transfers (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                action_id INTEGER NOT NULL UNIQUE,
                source_ship_id INTEGER NOT NULL,
                target_ship_id INTEGER NOT NULL,
                auxiliary_id INTEGER NOT NULL,
                kind $text NOT NULL,
                resource_type $nullableText,
                amount $decimal NULL,
                item_ids_json TEXT NOT NULL,
                status $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(action_id) REFERENCES others_actions(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_transfers_source_status ON others_inventory_transfers(source_ship_id, status)",
            "CREATE TABLE IF NOT EXISTS others_crafts (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                action_id INTEGER NOT NULL UNIQUE,
                ship_id INTEGER NOT NULL,
                assistant_auxiliary_id INTEGER NOT NULL,
                recipe_id $text NOT NULL,
                ingredients_json TEXT NOT NULL,
                output_space $decimal NOT NULL DEFAULT 0,
                status $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(action_id) REFERENCES others_actions(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_crafts_ship_status ON others_crafts(ship_id, status, public_id)",
            "CREATE TABLE IF NOT EXISTS others_harvests (
                id $id,
                action_id INTEGER NOT NULL UNIQUE,
                ship_id INTEGER NOT NULL,
                target_object_id $caseSensitiveText NOT NULL,
                phase $text NOT NULL,
                phase_started_at $text NOT NULL,
                auxiliary_count INTEGER NOT NULL,
                reserved_capacity $decimal NOT NULL,
                biological_carbon $decimal NOT NULL DEFAULT 0,
                pending_output_json TEXT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(action_id) REFERENCES others_actions(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_harvests_ship_phase ON others_harvests(ship_id, phase)",
            "CREATE TABLE IF NOT EXISTS others_swarm_participants (
                id $id,
                action_id INTEGER NOT NULL,
                auxiliary_id INTEGER NOT NULL,
                created_at $text NOT NULL,
                UNIQUE(action_id, auxiliary_id),
                FOREIGN KEY(action_id) REFERENCES others_actions(id),
                FOREIGN KEY(auxiliary_id) REFERENCES others_auxiliaries(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_swarm_participants_auxiliary ON others_swarm_participants(auxiliary_id)",
            "CREATE TABLE IF NOT EXISTS others_projectiles (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                launch_id INTEGER NOT NULL UNIQUE,
                action_id INTEGER NULL UNIQUE,
                launcher_kind $text NOT NULL,
                launcher_public_id $caseSensitiveText NOT NULL,
                target_public_id $caseSensitiveText NOT NULL,
                target_kind $text NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                status $text NOT NULL,
                launched_at $text NOT NULL,
                impact_at $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_projectiles_sector_status ON others_projectiles(sector_x, sector_y, sector_z, status)",
            "CREATE INDEX IF NOT EXISTS idx_others_projectiles_due ON others_projectiles(status, impact_at)",
            "CREATE TABLE IF NOT EXISTS missile_launches (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                launcher_kind $text NOT NULL,
                launcher_public_id $caseSensitiveText NOT NULL,
                player_id INTEGER NOT NULL,
                probe_id INTEGER NULL,
                manny_id INTEGER NULL,
                probe_item_id INTEGER NULL,
                others_action_id INTEGER NULL,
                others_item_id INTEGER NULL,
                target_public_id $caseSensitiveText NOT NULL,
                target_kind $text NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                status $text NOT NULL,
                projectile_public_id $caseSensitiveText NULL,
                launch_at $text NOT NULL,
                impact_at $nullableText,
                result $nullableText,
                scheduled_event_id INTEGER NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(player_id) REFERENCES players(id),
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id),
                FOREIGN KEY(manny_id) REFERENCES mannies(id),
                FOREIGN KEY(probe_item_id) REFERENCES probe_items(id),
                FOREIGN KEY(others_action_id) REFERENCES others_actions(id),
                FOREIGN KEY(others_item_id) REFERENCES others_inventory_items(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_missile_launches_probe_item_active ON missile_launches(probe_item_id, status)",
            "CREATE INDEX IF NOT EXISTS idx_missile_launches_others_item_active ON missile_launches(others_item_id, status)",
            "CREATE INDEX IF NOT EXISTS idx_missile_launches_player ON missile_launches(player_id, public_id)",
            "CREATE INDEX IF NOT EXISTS idx_missile_launches_status_due ON missile_launches(status, launch_at)",
            "CREATE TABLE IF NOT EXISTS others_laser_locks (
                id $id,
                action_id INTEGER NOT NULL UNIQUE,
                ship_id INTEGER NOT NULL,
                target_kind $text NOT NULL,
                target_public_id $caseSensitiveText NOT NULL,
                sector_x INTEGER NOT NULL,
                sector_y INTEGER NOT NULL,
                sector_z INTEGER NOT NULL,
                status $text NOT NULL,
                started_at $nullableText,
                accounted_until $nullableText,
                next_damage_at $nullableText,
                exhausts_at $nullableText,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                FOREIGN KEY(action_id) REFERENCES others_actions(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_laser_ship_status ON others_laser_locks(ship_id, status)",
            "CREATE TABLE IF NOT EXISTS others_projectile_history (
                id $id,
                projectile_public_id $caseSensitiveText NOT NULL UNIQUE,
                action_public_id $caseSensitiveText NOT NULL,
                result $text NOT NULL,
                details_json TEXT NOT NULL,
                resolved_at $text NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS others_damage_events (
                id $id,
                event_key $caseSensitiveText NOT NULL UNIQUE,
                target_kind $text NOT NULL,
                target_public_id $caseSensitiveText NOT NULL,
                damage INTEGER NOT NULL,
                created_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_damage_target ON others_damage_events(target_kind, target_public_id)",
            "CREATE TABLE IF NOT EXISTS others_cross_store_operations (
                id $id,
                public_id $caseSensitiveText NOT NULL UNIQUE,
                action_id INTEGER NULL,
                operation_type $text NOT NULL,
                payload_json TEXT NOT NULL,
                sql_applied INTEGER NOT NULL DEFAULT 0,
                sector_applied INTEGER NOT NULL DEFAULT 0,
                status $text NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_others_cross_store_status ON others_cross_store_operations(status, created_at)",
            "CREATE TABLE IF NOT EXISTS forum_categories (
                id $id,
                name $text NOT NULL,
                description TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at $text NOT NULL,
                updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_forum_categories_sort_order ON forum_categories(sort_order, id)",
            "CREATE TABLE IF NOT EXISTS forum_posts (
                id $id,
                category_id INTEGER NOT NULL,
                author_player_id INTEGER NOT NULL,
                title $text NOT NULL,
                pinned $boolean,
                first_message_id INTEGER NULL,
                message_count INTEGER NOT NULL DEFAULT 0,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                last_message_at $text NOT NULL,
                FOREIGN KEY(category_id) REFERENCES forum_categories(id),
                FOREIGN KEY(author_player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_forum_posts_recent ON forum_posts(pinned, last_message_at, id)",
            "CREATE INDEX IF NOT EXISTS idx_forum_posts_category_recent ON forum_posts(category_id, pinned, last_message_at, id)",
            "CREATE TABLE IF NOT EXISTS forum_messages (
                id $id,
                post_id INTEGER NOT NULL,
                author_player_id INTEGER NOT NULL,
                body TEXT NOT NULL,
                created_at $text NOT NULL,
                updated_at $text NOT NULL,
                edited_at $nullableText,
                FOREIGN KEY(post_id) REFERENCES forum_posts(id),
                FOREIGN KEY(author_player_id) REFERENCES players(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_forum_messages_post_recent ON forum_messages(post_id, created_at, id)",
        ];

        $statements = [...$statements, ...$this->detachedMannyStatements(), $this->othersKnownDepotsStatement(), ...$this->sectorStorageStatements(), ...$this->probeLootingStatements(), ...$this->schedulerStorageRecoveryStatements(), ...$this->reliquaryStatements(), ...$this->transportStatements()];

        $statements = array_values(array_filter($statements, static fn(string $statement): bool => $statement !== ''));

        if ($this->driver !== 'mysql') {
            return $statements;
        }

        return array_map(fn(string $statement): string => $this->withMysqlEngine($statement), $statements);
    }

    /** Canonical additions; existing installations use the explicit maintenance migration. */
    public function probeLootingTransferColumns(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255) NULL' : 'TEXT NULL';
        return ['source_probe_id' => 'INTEGER NULL', 'source_player_id' => 'INTEGER NULL',
            'source_activity_at' => $text, 'invalidated_at' => $text,
            'invalidation_reason' => $text, 'reservations_released_at' => $text];
    }

    public function probeLootingStatements(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
        $statements = [
            "CREATE TABLE IF NOT EXISTS player_probe_inspections (
                player_id INTEGER NOT NULL, probe_id INTEGER NOT NULL,
                inspected_at $text NOT NULL, observed_activity_at $text NOT NULL,
                PRIMARY KEY(player_id,probe_id),
                FOREIGN KEY(player_id) REFERENCES players(id) ON DELETE CASCADE,
                FOREIGN KEY(probe_id) REFERENCES neumann_probes(id) ON DELETE CASCADE)",
            "CREATE INDEX IF NOT EXISTS idx_probe_inspections_target ON player_probe_inspections(probe_id,player_id)",
            "CREATE TABLE IF NOT EXISTS probe_looting_alert_deliveries (
                event_key $text NOT NULL, probe_id INTEGER NOT NULL, delivered_at $text NOT NULL,
                PRIMARY KEY(event_key,probe_id))",
            "CREATE TABLE IF NOT EXISTS probe_looting_activity_initialization (
                initialization_key $text PRIMARY KEY, initialized_at $text NOT NULL,
                player_count INTEGER NOT NULL CHECK(player_count>=0))",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_source_probe ON sector_storage_transfers(source_probe_id,status,id)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_source_player ON sector_storage_transfers(source_player_id,status,id)",
        ];
        return $this->driver === 'mysql' ? array_map($this->withMysqlEngine(...), $statements) : $statements;
    }

    /** Canonical fleet depot knowledge schema, also used by the explicit migration. */
    public function othersKnownDepotsStatement(): string
    {
        $statement = 'CREATE TABLE IF NOT EXISTS others_known_depots (
            fleet_id INTEGER NOT NULL,
            sector_x INTEGER NOT NULL,
            sector_y INTEGER NOT NULL,
            sector_z INTEGER NOT NULL,
            PRIMARY KEY(fleet_id, sector_x, sector_y, sector_z),
            FOREIGN KEY(fleet_id) REFERENCES others_fleets(id) ON DELETE CASCADE
        )';

        return $this->driver === 'mysql' ? $this->withMysqlEngine($statement) : $statement;
    }

    /** Canonical container occupant schema, also used by the explicit migration. */
    public function detachedMannyStatements(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
        $decimal = $this->driver === 'mysql' ? 'DOUBLE' : 'REAL';
        $statements = [
            "CREATE TABLE IF NOT EXISTS detached_storage_container_mannies (
                manny_id INTEGER PRIMARY KEY,
                container_object_id $text NOT NULL,
                container_space $decimal NOT NULL,
                FOREIGN KEY(manny_id) REFERENCES mannies(id) ON DELETE CASCADE,
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE RESTRICT
            )",
            "CREATE INDEX IF NOT EXISTS idx_detached_mannies_container ON detached_storage_container_mannies(container_object_id)",
            "CREATE TABLE IF NOT EXISTS detached_storage_container_inspections (
                container_object_id $text NOT NULL,
                player_id INTEGER NOT NULL,
                PRIMARY KEY(container_object_id, player_id),
                FOREIGN KEY(container_object_id) REFERENCES detached_storage_containers(object_id) ON DELETE CASCADE,
                FOREIGN KEY(player_id) REFERENCES players(id) ON DELETE CASCADE
            )",
        ];
        array_push($statements, ...$this->mineableObjectStockStatements());
        array_push($statements, ...$this->miningOrderLockStatements());
        array_push($statements, ...$this->miningAdmissionLockStatements());
        array_push($statements, ...$this->probeOperationStatements());
        array_push($statements, ...$this->storageMigrationStatements());
        return $this->driver === 'mysql'
            ? array_map(fn(string $statement): string => $this->withMysqlEngine($statement), $statements)
            : $statements;
    }

    /** Maintenance gate and durable receipts, including events subsequently deleted. */
    public function storageMigrationStatements(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
        $statements = ["CREATE TABLE IF NOT EXISTS storage_migrations (name $text PRIMARY KEY, migration_id $text NOT NULL, state $text NOT NULL, plan_hash $text NULL)",
            "CREATE TABLE IF NOT EXISTS storage_migration_recalls (event_id INTEGER PRIMARY KEY, migration_id $text NOT NULL, result_json TEXT NOT NULL)"];
        return $this->driver === 'mysql' ? array_map($this->withMysqlEngine(...), $statements) : $statements;
    }

    public function probeOperationStatements(): array
    {
        $text = $this->driver === 'mysql' ? 'VARCHAR(255)' : 'TEXT';
        $statements = [
            'CREATE TABLE IF NOT EXISTS probe_operation_gates (probe_id INTEGER PRIMARY KEY, closed INTEGER NOT NULL DEFAULT 0)',
            "CREATE TABLE IF NOT EXISTS probe_operations (token $text NOT NULL, probe_id INTEGER NOT NULL, expires_at BIGINT NOT NULL, PRIMARY KEY(token,probe_id))",
            'CREATE INDEX IF NOT EXISTS idx_probe_operations_probe ON probe_operations(probe_id,expires_at)',
            "CREATE TABLE IF NOT EXISTS probe_losses (probe_id INTEGER PRIMARY KEY, reason $text NOT NULL, causal_at $text NOT NULL, state $text NOT NULL, replacement_probe_id INTEGER NULL, scheduled_event_id INTEGER NULL, updated_at $text NOT NULL)",
        ];
        return $this->driver === 'mysql' ? array_map(fn(string $sql): string => $this->withMysqlEngine($sql), $statements) : $statements;
    }

    /** Dedicated to global mining admission; no stock row or owner lifetime coupling. */
    public function miningAdmissionLockStatements(): array
    {
        $identity = $this->driver === 'mysql' ? 'VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $sql = "CREATE TABLE IF NOT EXISTS mining_admission_locks (object_id $identity NOT NULL PRIMARY KEY)";
        return [$this->driver === 'mysql' ? $this->withMysqlEngine($sql) : $sql];
    }

    /** Also used by the explicit schema migration; never imports or repairs existing data. */
    public function miningOrderLockStatements(): array
    {
        $identity = $this->driver === 'mysql' ? 'VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $sql = "CREATE TABLE IF NOT EXISTS mining_order_locks (
            probe_id INTEGER NOT NULL,
            object_id $identity NOT NULL,
            PRIMARY KEY(probe_id, object_id),
            FOREIGN KEY(probe_id) REFERENCES neumann_probes(id) ON DELETE CASCADE
        )";
        return [$this->driver === 'mysql' ? $this->withMysqlEngine($sql) : $sql];
    }

    /** Also used by the explicit schema migration; never imports or repairs existing data. */
    public function mineableObjectStockStatements(): array
    {
        $identity = $this->driver === 'mysql' ? 'VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $key = $this->driver === 'mysql' ? 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin' : 'TEXT COLLATE BINARY';
        $number = $this->driver === 'mysql' ? 'DOUBLE' : 'REAL';
        $version = $this->driver === 'mysql' ? 'BIGINT' : 'INTEGER';
        $statements = [
            "CREATE TABLE IF NOT EXISTS mineable_object_identities (
                object_id $identity NOT NULL PRIMARY KEY,
                creation_key $key NULL UNIQUE,
                CHECK(length(object_id) BETWEEN 1 AND 255)
            )",
            "CREATE TABLE IF NOT EXISTS mineable_object_stocks (
                object_id $identity NOT NULL PRIMARY KEY,
                deuterium $number NOT NULL CHECK(deuterium >= 0),
                metals $number NOT NULL CHECK(metals >= 0),
                ice $number NOT NULL CHECK(ice >= 0),
                carbon_compounds $number NOT NULL CHECK(carbon_compounds >= 0),
                version $version NOT NULL DEFAULT 1 CHECK(version >= 1),
                FOREIGN KEY(object_id) REFERENCES mineable_object_identities(object_id)
            )",
        ];
        return $this->driver === 'mysql' ? array_map($this->withMysqlEngine(...), $statements) : $statements;
    }

    /** Additive canonical columns for the explicit upgrade of existing inventories. */
    public function sectorStorageColumnDefinitions(): array
    {
        $text=$this->driver==='mysql'?'VARCHAR(255)':'TEXT';
        $number=$this->driver==='mysql'?'DOUBLE':'REAL';
        return [
            'others_inventory_items'=>['name'=>"$text NOT NULL DEFAULT 'Objet'",'metadata_json'=>"TEXT NOT NULL DEFAULT '{\"technology\":\"others\",\"fabricator\":\"others\"}'"],
            'probe_items'=>['reserved_transfer_id'=>'INTEGER NULL'],
            'storage_containers'=>['storage_version'=>'INTEGER NOT NULL DEFAULT 1'],
            'storage_container_resources'=>['reserved_amount'=>"$number NOT NULL DEFAULT 0"],
            'detached_storage_containers'=>['storage_version'=>'INTEGER NOT NULL DEFAULT 1'],
            'detached_storage_container_resources'=>['reserved_amount'=>"$number NOT NULL DEFAULT 0"],
            'detached_storage_container_items'=>['reserved_transfer_id'=>'INTEGER NULL','created_at'=>"$text NOT NULL DEFAULT ''",'updated_at'=>"$text NOT NULL DEFAULT ''"],
        ];
    }

    public function sectorEffectPayloadColumn(): string
    {
        return $this->driver === 'mysql' ? 'LONGTEXT NOT NULL' : 'TEXT NOT NULL';
    }

    /** Canonical storage schema, also used by the explicit migration. */
    public function sectorStorageStatements(): array
    {
        $lootingColumns = [];
        foreach ($this->probeLootingTransferColumns() as $name => $definition) { $lootingColumns[] = "$name $definition"; }
        $lootingColumns = implode(",\n", $lootingColumns);
        $id = $this->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $text = $this->driver === 'mysql' ? 'VARCHAR(255) COLLATE utf8mb4_bin' : 'TEXT';
        $number = $this->driver === 'mysql' ? 'DOUBLE' : 'REAL';
        $statements = [
            "CREATE TABLE IF NOT EXISTS germination_depots (
                id $id, public_id $text NOT NULL UNIQUE,
                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                state $text NOT NULL DEFAULT 'sealed' CHECK(state IN ('sealed','impacted','open')),
                version INTEGER NOT NULL DEFAULT 1, construction_action_id INTEGER NOT NULL UNIQUE,
                created_at $text NOT NULL, opened_at $text NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_germination_depots_sector ON germination_depots(sector_x,sector_y,sector_z,id)",
            "CREATE TABLE IF NOT EXISTS germination_depot_resources (
                depot_id INTEGER NOT NULL, resource_type $text NOT NULL,
                amount $number NOT NULL DEFAULT 0, reserved_amount $number NOT NULL DEFAULT 0,
                PRIMARY KEY(depot_id,resource_type),
                CHECK(amount >= 0 AND reserved_amount >= 0 AND reserved_amount <= amount),
                FOREIGN KEY(depot_id) REFERENCES germination_depots(id)
            )",
            "CREATE TABLE IF NOT EXISTS germination_depot_items (
                id $id, depot_id INTEGER NOT NULL, public_id $text NOT NULL UNIQUE,
                type $text NOT NULL, name $text NOT NULL, container_space $number NOT NULL,
                metadata_json TEXT NOT NULL, reserved_transfer_id INTEGER NULL,
                created_at $text NOT NULL, updated_at $text NOT NULL,
                CHECK(container_space > 0), FOREIGN KEY(depot_id) REFERENCES germination_depots(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_germination_depot_items_page ON germination_depot_items(depot_id,id)",
            "CREATE TABLE IF NOT EXISTS germination_depot_probe_knowledge (
                depot_id INTEGER NOT NULL, probe_id INTEGER NOT NULL,
                inspected_at $text NOT NULL, access_discovered_at $text NULL,
                PRIMARY KEY(depot_id,probe_id), FOREIGN KEY(depot_id) REFERENCES germination_depots(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_germination_knowledge_probe ON germination_depot_probe_knowledge(probe_id,depot_id)",
            "CREATE TABLE IF NOT EXISTS probe_command_keys (
                player_id INTEGER NOT NULL, idempotency_key $text NOT NULL,
                request_method $text NOT NULL, request_path $text NOT NULL, request_body_hash $text NOT NULL,
                response_status INTEGER NOT NULL, response_body_json TEXT NOT NULL, created_at $text NOT NULL,
                PRIMARY KEY(player_id,idempotency_key)
            )",
            "CREATE TABLE IF NOT EXISTS sector_storage_transfers (
                id $id, public_id $text NOT NULL UNIQUE, player_id INTEGER NOT NULL,
                actor_kind $text NOT NULL CHECK(actor_kind IN ('others_auxiliary','others_ship','manny')),
                actor_public_id $text NOT NULL, others_ship_id INTEGER NULL, probe_id INTEGER NULL,
                others_action_id INTEGER NULL UNIQUE, manny_id INTEGER NULL,
                external_storage_kind $text NOT NULL CHECK(external_storage_kind IN ('depot','detached','container')),
                external_storage_id $text NOT NULL, object_public_id $text NULL, container_id INTEGER NULL, container_public_id $text NULL,
                direction $text NOT NULL CHECK(direction IN ('to_storage','from_storage')),
                status $text NOT NULL CHECK(status IN ('queued','succeeded','failed','canceled')),
                version INTEGER NOT NULL DEFAULT 1, manifest_json TEXT NOT NULL,
                resources_json TEXT NOT NULL, items_json TEXT NOT NULL,
                started_at $text NOT NULL, ends_at $text NOT NULL,
                result_json TEXT NULL, error_json TEXT NULL, $lootingColumns, updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_actor ON sector_storage_transfers(actor_kind,actor_public_id,status)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_ship ON sector_storage_transfers(others_ship_id,status)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_probe ON sector_storage_transfers(probe_id,status)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_manny ON sector_storage_transfers(manny_id,status,id)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_object ON sector_storage_transfers(object_public_id,status,id)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_container ON sector_storage_transfers(container_id,status)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_external ON sector_storage_transfers(external_storage_kind,external_storage_id,status)",
            "CREATE INDEX IF NOT EXISTS idx_sector_transfers_due ON sector_storage_transfers(status,ends_at,id)",
            "CREATE TABLE IF NOT EXISTS sector_storage_resource_reservations (
                transfer_id INTEGER NOT NULL, inventory_kind $text NOT NULL, inventory_id $text NOT NULL,
                resource_type $text NOT NULL, amount $number NOT NULL CHECK(amount > 0),
                PRIMARY KEY(transfer_id,inventory_kind,inventory_id,resource_type),
                FOREIGN KEY(transfer_id) REFERENCES sector_storage_transfers(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_sector_resource_reservations_source ON sector_storage_resource_reservations(inventory_kind,inventory_id,resource_type)",
            "CREATE TABLE IF NOT EXISTS sector_storage_capacity_reservations (
                transfer_id INTEGER NOT NULL, inventory_kind $text NOT NULL, inventory_id $text NOT NULL,
                amount $number NOT NULL CHECK(amount > 0),
                PRIMARY KEY(transfer_id,inventory_kind,inventory_id), FOREIGN KEY(transfer_id) REFERENCES sector_storage_transfers(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_sector_capacity_reservations_destination ON sector_storage_capacity_reservations(inventory_kind,inventory_id)",
            "CREATE TABLE IF NOT EXISTS sector_storage_item_claims (
                inventory_kind $text NOT NULL, inventory_id $text NOT NULL, item_public_id $text NOT NULL,
                transfer_id INTEGER NOT NULL, PRIMARY KEY(inventory_kind,inventory_id,item_public_id),
                FOREIGN KEY(transfer_id) REFERENCES sector_storage_transfers(id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_sector_item_claims_transfer ON sector_storage_item_claims(transfer_id)",
            "CREATE TABLE IF NOT EXISTS sector_effect_locks (
                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                PRIMARY KEY(sector_x,sector_y,sector_z)
            )",
            "CREATE TABLE IF NOT EXISTS sector_effects (
                id $id, operation_id $text NOT NULL UNIQUE,
                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                effect_type $text NOT NULL CHECK(effect_type IN ('add_object','consume_object','patch_objects','create_sector')),
                object_id $text NOT NULL, payload_json {$this->sectorEffectPayloadColumn()},
                status $text NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
                last_error TEXT NULL, created_at $text NOT NULL, updated_at $text NOT NULL
            )",
            "CREATE INDEX IF NOT EXISTS idx_sector_effects_pending ON sector_effects(status,id)",
            "CREATE INDEX IF NOT EXISTS idx_sector_effects_delivery ON sector_effects(sector_x,sector_y,sector_z,status,id)",
            "CREATE INDEX IF NOT EXISTS idx_sector_effects_object ON sector_effects(object_id,status)",
            "CREATE INDEX IF NOT EXISTS idx_sector_effects_sector ON sector_effects(sector_x,sector_y,sector_z,status,effect_type)",
            "CREATE TABLE IF NOT EXISTS anomaly_broadcasts (
                id $id, public_id $text NOT NULL UNIQUE, depot_id INTEGER NOT NULL UNIQUE,
                sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                opened_at $text NOT NULL, status $text NOT NULL DEFAULT 'pending',
                probe_high_watermark INTEGER NOT NULL, ship_high_watermark INTEGER NOT NULL,
                probe_cursor INTEGER NOT NULL DEFAULT 0, ship_cursor INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY(depot_id) REFERENCES germination_depots(id)
            )",
            "CREATE TABLE IF NOT EXISTS anomaly_broadcast_recipient_counts (
                broadcast_id INTEGER NOT NULL, recipient_kind $text NOT NULL,
                expected_count INTEGER NOT NULL CHECK(expected_count >= 0),
                PRIMARY KEY(broadcast_id,recipient_kind), FOREIGN KEY(broadcast_id) REFERENCES anomaly_broadcasts(id)
            )",
            "CREATE TABLE IF NOT EXISTS anomaly_broadcast_deliveries (
                broadcast_id INTEGER NOT NULL, recipient_kind $text NOT NULL, recipient_id INTEGER NOT NULL,
                player_id INTEGER NOT NULL, sector_x INTEGER NOT NULL, sector_y INTEGER NOT NULL, sector_z INTEGER NOT NULL,
                message TEXT NOT NULL, PRIMARY KEY(broadcast_id,recipient_kind,recipient_id),
                FOREIGN KEY(broadcast_id) REFERENCES anomaly_broadcasts(id)
            )",
        ];
        return $this->driver === 'mysql'
            ? array_map(fn(string $sql): string => $this->withMysqlEngine($sql), $statements)
            : $statements;
    }

    private function withMysqlEngine(string $statement): string
    {
        if (!str_starts_with(strtoupper(ltrim($statement)), 'CREATE TABLE')) {
            return $statement;
        }

        if (stripos($statement, 'ENGINE=') !== false) {
            return $statement;
        }

        return rtrim($statement) . ' ENGINE=InnoDB';
    }
}
