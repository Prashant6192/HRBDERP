<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Camera-verified packing.
 *
 * - packing_agents: the small recording service that runs on a PC in the
 *   warehouse, next to the cameras. It reaches the ERP; nothing reaches it.
 * - packing_stations: a packing table, in a store, recorded by one agent.
 * - packing_cameras: the cameras over a table (EZVIZ over RTSP, ONVIF or
 *   EZVIZ's own cloud). The password is kept encrypted.
 * - packing_sessions: one parcel packed at one table by one person, from
 *   the label scan to the seal, with what was expected and what was scanned.
 * - packing_session_events: every scan and every step, in order, each row
 *   chained to the one before by a SHA-256 hash. Rows are never changed.
 * - packing_evidence: the video and the photographs, with their checksums.
 * - packing_uploads: a file arriving from an agent in pieces.
 * - packing_overrides: a supervisor letting a parcel go without the proof.
 * - packing_agent_commands: "test this camera" and the like, for an agent.
 * - packing_settings: how long the evidence is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packing_agents', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->foreignId('facility_id')->nullable()->constrained('facilities')->nullOnDelete();
            // SHA-256 of the agent's key; the key itself is shown once.
            $table->char('token_hash', 64)->unique();
            $table->string('token_hint', 8);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('last_seen_at')->nullable();
            $table->string('last_ip', 64)->nullable();
            $table->string('version', 32)->nullable();
            // The agent's clock less the ERP's, in milliseconds.
            $table->integer('clock_offset_ms')->nullable();
            $table->jsonb('status')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('packing_stations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->foreignId('agent_id')->nullable()->constrained('packing_agents')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            // Parcels packed in this store cannot be handed to the courier
            // without complete camera evidence (or a supervisor's override).
            $table->boolean('require_evidence')->default(false);
            // No new parcel can be opened while a camera here is down.
            $table->boolean('block_when_camera_offline')->default(false);
            $table->boolean('ai_enabled')->default(false);
            $table->boolean('weight_check')->default(false);
            $table->unsignedInteger('weight_tolerance_grams')->default(50);
            $table->unsignedSmallInteger('pre_roll_seconds')->default(5);
            $table->unsignedSmallInteger('post_roll_seconds')->default(3);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('packing_cameras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('station_id')->constrained('packing_stations')->cascadeOnDelete();
            $table->string('name', 120);
            // overview: the whole table; label: close on the label.
            $table->string('role', 16)->default('overview');
            $table->string('model', 64)->nullable();
            // rtsp, onvif or ezviz_cloud.
            $table->string('protocol', 16)->default('rtsp');
            $table->string('ip_address', 64)->nullable();
            $table->unsignedInteger('rtsp_port')->default(554);
            $table->unsignedInteger('onvif_port')->nullable();
            $table->string('stream_path', 191)->default('/ch1/main');
            $table->string('username', 64)->default('admin');
            // EZVIZ's verification code (the camera's sticker), encrypted.
            $table->text('password')->nullable();
            $table->string('serial_number', 64)->nullable();
            $table->unsignedSmallInteger('channel_no')->default(1);
            $table->string('cloud_app_key', 128)->nullable();
            $table->text('cloud_app_secret')->nullable();
            $table->boolean('record_audio')->default(false);
            // Where the parcel sits in the picture, as fractions of it, for
            // the visual check: {x, y, w, h}.
            $table->jsonb('parcel_area')->nullable();
            $table->boolean('is_active')->default(true);
            // online, offline, stalled or unknown, as the agent last said.
            $table->string('health', 16)->default('unknown');
            $table->timestampTz('health_at')->nullable();
            $table->timestampTz('last_frame_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->string('resolution', 32)->nullable();
            $table->decimal('fps', 6, 2)->nullable();
            $table->string('codec', 16)->nullable();
            $table->timestamps();
        });

        Schema::create('packing_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shipment_id')->constrained('shipments');
            $table->foreignId('station_id')->nullable()->constrained('packing_stations')->nullOnDelete();
            $table->foreignId('packer_id')->constrained('users');
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->foreignId('marketplace_id')->nullable()->constrained('marketplaces')->nullOnDelete();
            $table->string('order_number', 64)->nullable()->index();
            $table->string('awb', 64)->nullable()->index();
            $table->string('opened_with', 255);
            // open, sealed or abandoned.
            $table->string('state', 16)->default('open');
            // awaiting, complete, incomplete or not_required.
            $table->string('evidence_status', 16)->default('awaiting');
            // pending, verified, needs_review, failed or overridden.
            $table->string('verification', 16)->default('pending');
            // off, pending, passed, discrepancy, needs_review or reviewed.
            $table->string('ai_status', 16)->default('off');
            $table->decimal('ai_confidence', 5, 4)->nullable();
            $table->jsonb('ai_result')->nullable();
            $table->jsonb('expected');
            $table->jsonb('scanned');
            $table->jsonb('by_eye')->nullable();
            $table->jsonb('discrepancies')->nullable();
            $table->unsignedInteger('wrong_scans')->default(0);
            $table->unsignedInteger('excess_scans')->default(0);
            $table->string('label_code', 255)->nullable();
            $table->boolean('label_matches')->nullable();
            $table->unsignedInteger('expected_weight_grams')->nullable();
            $table->unsignedInteger('actual_weight_grams')->nullable();
            $table->timestampTz('started_at', 3);
            $table->timestampTz('all_in_at', 3)->nullable();
            $table->timestampTz('sealed_at', 3)->nullable();
            $table->timestampTz('ended_at', 3)->nullable();
            $table->string('end_reason', 255)->nullable();
            $table->timestampTz('evidence_completed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestampTz('disputed_at')->nullable();
            $table->foreignId('disputed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('dispute_note', 500)->nullable();
            $table->timestampTz('dispute_resolved_at')->nullable();
            $table->string('dispute_resolution', 500)->nullable();
            $table->timestampTz('evidence_expires_at')->nullable();
            $table->timestampTz('evidence_purged_at')->nullable();
            $table->timestamps();

            $table->index(['station_id', 'state']);
            $table->index(['packer_id', 'started_at']);
            $table->index(['warehouse_id', 'started_at']);
            $table->index(['verification', 'started_at']);
        });

        Schema::create('packing_session_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('packing_sessions');
            $table->unsignedInteger('seq');
            $table->string('type', 32);
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('code', 255)->nullable();
            $table->jsonb('data')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('packing_agents')->nullOnDelete();
            $table->timestampTz('occurred_at', 3);
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
            $table->timestampTz('created_at', 3)->nullable();

            $table->unique(['session_id', 'seq']);
            $table->index(['type', 'occurred_at']);
        });

        Schema::create('packing_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('packing_sessions');
            $table->foreignId('camera_id')->nullable()->constrained('packing_cameras')->nullOnDelete();
            // video, open_photo, sealed_photo, label_photo.
            $table->string('kind', 16);
            $table->string('disk', 32);
            $table->string('path', 255);
            $table->string('mime', 64);
            $table->unsignedBigInteger('bytes');
            $table->char('sha256', 64);
            $table->timestampTz('started_at', 3)->nullable();
            $table->timestampTz('ended_at', 3)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->jsonb('gaps')->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->timestamps();

            $table->unique(['session_id', 'kind', 'camera_id']);
        });

        Schema::create('packing_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('agent_id')->constrained('packing_agents')->cascadeOnDelete();
            $table->foreignId('session_id')->constrained('packing_sessions')->cascadeOnDelete();
            $table->foreignId('camera_id')->nullable()->constrained('packing_cameras')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('mime', 64);
            $table->unsignedBigInteger('total_bytes');
            $table->char('sha256', 64);
            $table->unsignedInteger('chunk_bytes');
            $table->jsonb('received')->nullable();
            $table->jsonb('meta')->nullable();
            // receiving, complete or failed.
            $table->string('status', 16)->default('receiving');
            $table->timestamps();
        });

        Schema::create('packing_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments');
            $table->foreignId('session_id')->nullable()->constrained('packing_sessions')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->string('reason', 500);
            $table->jsonb('missing')->nullable();
            $table->timestampTz('created_at', 3);
        });

        Schema::create('packing_agent_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('packing_agents')->cascadeOnDelete();
            $table->foreignId('camera_id')->nullable()->constrained('packing_cameras')->cascadeOnDelete();
            // test, snapshot.
            $table->string('type', 16);
            // pending, sent, done or failed.
            $table->string('status', 16)->default('pending');
            $table->jsonb('result')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('done_at')->nullable();
            $table->timestamps();
        });

        Schema::create('packing_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('retention_days')->default(90);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('items', function (Blueprint $table) {
            // What one piece weighs packed, for the parcel weight check.
            $table->unsignedInteger('unit_weight_grams')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            // One open session per parcel, and one per packing table.
            DB::statement("CREATE UNIQUE INDEX packing_sessions_one_open_per_shipment ON packing_sessions (shipment_id) WHERE state = 'open'");
            DB::statement("CREATE UNIQUE INDEX packing_sessions_one_open_per_station ON packing_sessions (station_id) WHERE state = 'open' AND station_id IS NOT NULL");

            // The event chain and the overrides are written once and never
            // changed or removed, whatever the application asks for.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION packing_refuse_change() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'Packing evidence records cannot be changed or deleted (%).', TG_TABLE_NAME;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER packing_session_events_append_only
                    BEFORE UPDATE OR DELETE ON packing_session_events
                    FOR EACH ROW EXECUTE FUNCTION packing_refuse_change();

                CREATE TRIGGER packing_overrides_append_only
                    BEFORE UPDATE OR DELETE ON packing_overrides
                    FOR EACH ROW EXECUTE FUNCTION packing_refuse_change();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS packing_session_events_append_only ON packing_session_events');
            DB::unprepared('DROP TRIGGER IF EXISTS packing_overrides_append_only ON packing_overrides');
            DB::unprepared('DROP FUNCTION IF EXISTS packing_refuse_change()');
        }

        Schema::table('items', fn (Blueprint $table) => $table->dropColumn('unit_weight_grams'));

        foreach (['packing_settings', 'packing_agent_commands', 'packing_overrides', 'packing_uploads', 'packing_evidence',
            'packing_session_events', 'packing_sessions', 'packing_cameras', 'packing_stations', 'packing_agents'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
