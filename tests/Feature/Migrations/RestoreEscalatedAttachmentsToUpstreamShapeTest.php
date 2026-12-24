<?php

use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Pins the shape of escalated_attachments that escalated's own unedited code
 * needs. An attachment belongs to escalated's own Ticket or Reply, which carry
 * integer keys and name themselves through getMorphClass() under the enforced
 * morph map. On this platform the column was typed uuid (the platform's UUID
 * conversion swept it in) and neither owner had an alias, so a ticket key could
 * be neither stored nor compared, and the eager-loads that compare it were
 * edited out of the vendor package after every install. The migration restores
 * the integer key type and renames owners recorded under their class name; the
 * aliases themselves live in AppServiceProvider. A re-squash of the migrations
 * must carry the bigint column into the baseline.
 *
 * The migration's down() and up() run for real here, inside the test's
 * transaction (this directory is the 'ddl-serial' group in tests/Pest.php).
 */

function attachmentIdType(): ?string
{
    $row = DB::selectOne(
        'SELECT data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
        [config('escalated.table_prefix').'attachments', 'attachable_id'],
    );

    return $row?->data_type;
}

function attachmentRow(?string $attachableId, string $attachableType): array
{
    return [
        'attachable_type' => $attachableType,
        'attachable_id' => $attachableId,
        'filename' => 'notes.txt',
        'original_filename' => 'notes.txt',
        'mime_type' => 'text/plain',
        'size' => 1,
        'disk' => 'public',
        'path' => 'escalated/attachments/notes.txt',
        'created_at' => now(),
        'updated_at' => now(),
    ];
}

function attachmentsMigration(): object
{
    return require database_path('migrations/2026_12_24_231758_restore_escalated_attachments_to_upstream_shape.php');
}

it('restores attachable_id to the integer key type, reversibly', function () {
    $table = config('escalated.table_prefix').'attachments';
    $index = $table.'_attachable_type_attachable_id_index';
    $indexNames = fn () => collect(Schema::getIndexes($table))->pluck('name');

    expect(attachmentIdType())->toBe('bigint');
    expect($indexNames())->toContain($index);

    attachmentsMigration()->down();

    expect(attachmentIdType())->toBe('uuid');

    attachmentsMigration()->up();

    expect(attachmentIdType())->toBe('bigint');
    expect($indexNames())->toContain($index);
});

it('keeps a link that is an integer key spelled as a uuid, and a missing link', function () {
    $attachments = config('escalated.table_prefix').'attachments';
    $migration = attachmentsMigration();

    $migration->down();

    $keyed = DB::table($attachments)->insertGetId(attachmentRow('00000000-0000-0000-0000-000000000042', 'escalated_ticket'));
    $unlinked = DB::table($attachments)->insertGetId(attachmentRow(null, 'escalated_ticket'));

    $migration->up();

    expect(DB::table($attachments)->where('id', $keyed)->value('attachable_id'))->toBe(42);
    expect(DB::table($attachments)->where('id', $unlinked)->value('attachable_id'))->toBeNull();
});

it('refuses to convert a value that is not a ticket or reply key', function () {
    $attachments = config('escalated.table_prefix').'attachments';
    $migration = attachmentsMigration();

    $migration->down();

    DB::table($attachments)->insert(attachmentRow('3f2504e0-4f89-41d3-9a0c-0305e82c3301', 'escalated_ticket'));

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, '1 value(s) that are not ticket or reply keys');

    expect(attachmentIdType())->toBe('uuid');
    expect(DB::table($attachments)->count())->toBe(1);
});

it('renames an owner recorded under its class name to its alias, and leaves other owners alone', function () {
    $attachments = config('escalated.table_prefix').'attachments';

    // Before the morph map was enforced the owner was stored by class name.
    DB::table($attachments)->insert(attachmentRow(null, Reply::class));
    DB::table($attachments)->insert(attachmentRow(null, Ticket::class));
    DB::table($attachments)->insert(attachmentRow(null, 'escalated_contact'));

    attachmentsMigration()->up();

    $ownerOf = fn (string $type) => DB::table($attachments)->where('attachable_type', $type)->count();

    expect($ownerOf('escalated_reply'))->toBe(1);
    expect($ownerOf('escalated_ticket'))->toBe(1);
    expect($ownerOf('escalated_contact'))->toBe(1);
    expect(DB::table($attachments)->whereIn('attachable_type', [Ticket::class, Reply::class])->count())->toBe(0);
});
