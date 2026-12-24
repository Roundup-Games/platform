<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Pins the escalated-laravel schema that its 1.9.26 code reads. The package is
 * publishes-only (no loadMigrationsFrom): a new vendor migration never runs here
 * until it is copied into database/migrations, and three dependency refreshes in
 * a row (1.9.10 -> 1.9.26) copied none. The code reaches these objects only
 * behind features that are off here (staff API, AI assist, MCP, SSO, two
 * factor), so nothing failed; the gap was latent.
 *
 * User references in the new tables must come out uuid like every other user
 * reference on the platform: upstream builds them with Escalated::userMorphs()
 * and Escalated::userForeignColumn(), which take the type from the host User
 * model.
 *
 * The migrations' down() and up() run for real here, inside the test's
 * transaction (this directory is the 'ddl-serial' group in tests/Pest.php).
 */

function escalatedColumnType(string $suffix, string $column): ?string
{
    $row = DB::selectOne(
        'SELECT data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
        [config('escalated.table_prefix').$suffix, $column],
    );

    return $row?->data_type;
}

it('adds the staff API contract v1 columns to API tokens, reversibly', function () {
    $table = config('escalated.table_prefix').'api_tokens';
    $migration = require database_path('migrations/2026_11_26_000001_add_kind_to_escalated_api_tokens.php');

    expect(Schema::hasColumns($table, ['kind', 'extension_id']))->toBeTrue();

    $migration->down();

    expect(Schema::hasColumns($table, ['kind', 'extension_id']))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumns($table, ['kind', 'extension_id']))->toBeTrue();
});

it('records the last accepted two-factor time step, reversibly', function () {
    $table = config('escalated.table_prefix').'two_factor';
    $migration = require database_path('migrations/2026_10_29_000001_add_last_used_step_to_two_factor.php');

    expect(Schema::hasColumn($table, 'last_used_step'))->toBeTrue();

    $migration->down();

    expect(Schema::hasColumn($table, 'last_used_step'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn($table, 'last_used_step'))->toBeTrue();
});

it('creates a table upstream added since the baseline, reversibly', function (string $file, string $suffix) {
    $table = config('escalated.table_prefix').$suffix;
    $migration = require database_path('migrations/'.$file);

    expect(Schema::hasTable($table))->toBeTrue();

    $migration->down();

    expect(Schema::hasTable($table))->toBeFalse();

    $migration->up();

    expect(Schema::hasTable($table))->toBeTrue();
})->with([
    'browser extension sign-in codes' => ['2026_11_26_000002_create_escalated_api_token_codes.php', 'api_token_codes'],
    'AI assist connections' => ['2026_12_09_000001_create_escalated_ai_connections_table.php', 'ai_connections'],
    'AI assist request log' => ['2026_12_09_000002_create_escalated_ai_requests_table.php', 'ai_requests'],
    'SSO message ids' => ['2026_10_29_000002_create_escalated_sso_message_ids.php', 'sso_message_ids'],
]);

it('stores a user reference as uuid', function (string $suffix, string $column) {
    expect(escalatedColumnType($suffix, $column))->toBe('uuid');
})->with([
    'API token codes name their user' => ['api_token_codes', 'tokenable_id'],
    'AI requests name their user' => ['ai_requests', 'user_id'],
]);

it('copies a customised ticket setting into a row that still holds the seeded default, and only once', function () {
    $settings = config('escalated.table_prefix').'settings';
    $migration = require database_path('migrations/2026_12_07_000001_copy_customised_ticket_config_into_settings.php');
    $seeded = ['max_attachment_size_kb' => '10240', 'max_attachments_per_reply' => '5'];
    config([
        'escalated.tickets.max_attachment_size_kb' => 20480,
        'escalated.tickets.max_attachments_per_reply' => 3,
        'escalated.tickets.allow_customer_close' => false,
    ]);

    foreach ($seeded as $key => $value) {
        DB::table($settings)->updateOrInsert(['key' => $key], ['value' => $value]);
    }
    // An admin lowered this one below both the seeded and the configured value.
    DB::table($settings)->where('key', 'max_attachments_per_reply')->update(['value' => '1']);
    DB::table($settings)->where('key', 'allow_customer_close')->delete();

    $migration->up();
    $migration->up();

    $value = fn (string $key) => DB::table($settings)->where('key', $key)->value('value');

    expect($value('max_attachment_size_kb'))->toBe('20480');
    expect($value('max_attachments_per_reply'))->toBe('1');
    expect(DB::table($settings)->where('key', 'allow_customer_close')->exists())->toBeFalse();
});
