<?php

use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restores escalated_attachments to the shape escalated's own code expects.
 *
 * An attachment belongs to one of escalated's own models, Ticket or Reply, and
 * both carry integer keys; the package creates attachable_id with
 * morphs('attachable') and names the owner through getMorphClass(). Two things
 * on this platform kept that from working, and the package was edited after
 * every install to route around both:
 *
 * - The UUID conversion (568035cc) rightly made the USER references uuid but
 *   swept this morph into the same drop-and-recreate. A uuid attachable_id could
 *   only ever have held integer keys, and not even those: writing a ticket's key
 *   is rejected (invalid input syntax for type uuid) and eager-loading a
 *   ticket's or reply's attachments fails to plan (operator does not exist:
 *   uuid = integer). It is bigint again here.
 * - The enforced morph map had no alias for Ticket or Reply, so getMorphClass()
 *   threw on both. They are aliased in AppServiceProvider; an owner recorded
 *   under its class name before the map was enforced is renamed to its alias
 *   here, which is what every new row gets.
 *
 * A link survives the type change only in the one shape a uuid spelling of an
 * integer key can take: with the hyphens removed it is zeros followed by at
 * most 18 digits (a bigint carries 19; ticket and reply ids are small
 * sequences). NULL stays NULL. Any other value means the column holds something
 * this platform cannot express as a ticket or reply key, and the migration
 * refuses — naming the count — before touching the table, rather than dropping
 * or orphaning it.
 *
 * PostgreSQL rebuilds the (attachable_type, attachable_id) index together with
 * the column. bigint has no cast back to uuid, so down() releases the links;
 * that is also what the forward conversion left behind.
 *
 * A re-squash of the migrations must carry the bigint column into the baseline.
 */
return new class extends Migration
{
    private const COLUMN = 'attachable_id';

    /** An attachment owner => its alias in the enforced morph map. */
    private const OWNER_ALIASES = [
        Reply::class => 'escalated_reply',
        Ticket::class => 'escalated_ticket',
    ];

    public function up(): void
    {
        $table = config('escalated.table_prefix', 'escalated_').'attachments';
        $column = self::COLUMN;

        foreach (self::OWNER_ALIASES as $class => $alias) {
            DB::table($table)->where('attachable_type', $class)->update(['attachable_type' => $alias]);
        }

        if ($this->columnType($table) !== 'uuid') {
            return;
        }

        $notAnIntegerKey = "NOT (regexp_replace({$column}::text, '-', '', 'g') ~ '^0*[0-9]{1,18}$')";
        $unconvertible = DB::table($table)->whereNotNull($column)->whereRaw($notAnIntegerKey)->count();

        if ($unconvertible > 0) {
            throw new RuntimeException(sprintf(
                '%s.%s holds %d value(s) that are not ticket or reply keys; refusing to convert them.',
                $table,
                $column,
                $unconvertible,
            ));
        }

        DB::statement(
            'ALTER TABLE '.$this->quoteIdentifier($table)
            ." ALTER COLUMN {$column} TYPE bigint"
            ." USING NULLIF(regexp_replace({$column}::text, '-', '', 'g'), '')::bigint"
        );
    }

    public function down(): void
    {
        $table = config('escalated.table_prefix', 'escalated_').'attachments';
        $column = self::COLUMN;

        if ($this->columnType($table) !== 'bigint') {
            return;
        }

        DB::statement(
            'ALTER TABLE '.$this->quoteIdentifier($table)
            ." ALTER COLUMN {$column} TYPE uuid USING NULL"
        );
    }

    private function columnType(string $table): ?string
    {
        if (! Schema::hasColumn($table, self::COLUMN)) {
            return null;
        }

        $column = DB::selectOne(
            'SELECT data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [$table, self::COLUMN],
        );

        return isset($column->data_type) && is_string($column->data_type) ? $column->data_type : null;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
