<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Which tables hold far more space than their rows need.
 *
 * Bloat is dead space: rows deleted or superseded that no vacuum has
 * reclaimed. Postgres' dead-tuple counter (pg_stat_user_tables.n_dead_tup)
 * cannot find it. The counter tracks only the changes it has seen, so it
 * reads zero for a table that is almost entirely dead once the statistics
 * were lost — on 2026-12-22 it read 0 for user_relationships, 350 MB holding
 * 7 rows — and it counts tuples, not bytes, so it calls normal churn in a
 * large table bloat. This measures bytes instead: the space a table takes on
 * disk next to the space its rows plausibly need.
 *
 * The need is an estimate, from the planner's row count (pg_class.reltuples)
 * and the analyser's average column widths (pg_stats), built to stay quiet
 * unless a table is dominated by surplus: the floor is a few pages whatever
 * the row count; large values live in TOAST and are left out of both sides;
 * and a table counts as bloated only when the surplus is both a material
 * number of bytes and at least half the table. Heap and index pages run at
 * 70-100% fill and rows carry alignment padding, so a healthy table reads as
 * 20-30% surplus — below the share at which anything is reported.
 *
 * What this reports is a reason to look, not a licence to act: reclaiming
 * the space is VACUUM FULL or pg_repack, and when is an operator's decision.
 */
class DatabaseBloat
{
    /** A surplus smaller than this is not worth an operator's attention. */
    public const int MIN_WASTE_BYTES = 10 * 1024 * 1024;

    /** Below this share of the table, a surplus is page fill and churn. */
    public const float MIN_WASTE_SHARE = 0.5;

    /** The tables examined: the largest on disk, where the bytes are. */
    private const int TABLES_EXAMINED = 60;

    private const int PAGE_BYTES = 8192;

    private const int TUPLE_OVERHEAD_BYTES = 24;

    /** A row's width when the analyser has never measured its columns. */
    private const int DEFAULT_ROW_WIDTH_BYTES = 64;

    private const int INDEX_ENTRY_BYTES = 40;

    /**
     * The bloated tables, largest surplus first, and what they waste.
     *
     * @return array{tables: list<array{name: string, waste: int}>, total_bytes: int, database_bytes: int|null}
     */
    public function report(): array
    {
        $tables = self::assess($this->tables());

        return [
            'tables' => $tables,
            'total_bytes' => array_sum(array_column($tables, 'waste')),
            'database_bytes' => $this->databaseBytes(),
        ];
    }

    /**
     * @param  list<array{name: string, rows: int, bytes: int, row_width: int, indexes: int}>  $tables
     * @return list<array{name: string, waste: int}>
     */
    public static function assess(array $tables): array
    {
        $bloated = [];

        foreach ($tables as $table) {
            $waste = $table['bytes'] - self::neededBytes($table);

            if ($waste >= self::MIN_WASTE_BYTES && $waste >= $table['bytes'] * self::MIN_WASTE_SHARE) {
                $bloated[] = ['name' => $table['name'], 'waste' => $waste];
            }
        }

        usort($bloated, fn (array $a, array $b): int => $b['waste'] <=> $a['waste']);

        return $bloated;
    }

    /**
     * The space the rows of a table plausibly need: a heap tuple each, an
     * index entry each, and never less than one page for the heap and one
     * for every index.
     *
     * @param  array{name: string, rows: int, bytes: int, row_width: int, indexes: int}  $table
     */
    private static function neededBytes(array $table): int
    {
        $rows = max($table['rows'], 1);
        $width = $table['row_width'] > 0 ? $table['row_width'] : self::DEFAULT_ROW_WIDTH_BYTES;
        $heap = max($rows * ($width + self::TUPLE_OVERHEAD_BYTES), self::PAGE_BYTES);

        return $heap + max($table['indexes'], 1) * max($rows * self::INDEX_ENTRY_BYTES, self::PAGE_BYTES);
    }

    /**
     * The largest tables on disk, with what the estimate needs. A table the
     * planner has never analysed (reltuples -1) is left out: nothing is
     * known about its rows.
     *
     * @return list<array{name: string, rows: int, bytes: int, row_width: int, indexes: int}>
     */
    protected function tables(): array
    {
        $rows = DB::select('
            select
                case when s.schemaname = \'public\' then s.relname else s.schemaname || \'.\' || s.relname end as name,
                floor(greatest(c.reltuples, 0))::bigint as rows,
                pg_relation_size(s.relid) + pg_indexes_size(s.relid) as bytes,
                coalesce((select sum(st.avg_width) from pg_stats st where st.schemaname = s.schemaname and st.tablename = s.relname), 0)::bigint as row_width,
                (select count(*) from pg_index i where i.indrelid = s.relid)::bigint as indexes
            from pg_stat_user_tables s
            join pg_class c on c.oid = s.relid
            where c.reltuples >= 0
            order by bytes desc
            limit '.self::TABLES_EXAMINED);

        $int = static fn (stdClass $row, string $column): int => is_numeric($value = ($row->{$column} ?? null)) ? (int) $value : 0;

        return array_values(array_map(static fn (stdClass $row): array => [
            'name' => (string) ($row->name ?? ''),
            'rows' => $int($row, 'rows'),
            'bytes' => $int($row, 'bytes'),
            'row_width' => $int($row, 'row_width'),
            'indexes' => $int($row, 'indexes'),
        ], $rows));
    }

    protected function databaseBytes(): ?int
    {
        $bytes = DB::scalar('select pg_database_size(current_database())');

        return is_numeric($bytes) ? (int) $bytes : null;
    }
}
