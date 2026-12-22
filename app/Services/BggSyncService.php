<?php

namespace App\Services;

use App\Dto\SyncResult;
use App\Dto\SyncWork;
use App\Exceptions\BggApiException;
use App\Exceptions\BggSyncSliceDeadlineReached;
use App\Models\BggSyncLog;
use App\Models\GameSystem;
use App\Models\GameSystemCategory;
use App\Models\GameSystemDesigner;
use App\Models\GameSystemFamily;
use App\Models\GameSystemMechanic;
use App\Models\GameSystemPublisher;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BggSyncService
{
    /**
     * Global sync mutex. The client's 2s rate-limit throttle is per-process —
     * two concurrent syncs (manual admin job + ticket listener + weekly sweep
     * all call this service) would double BGG request pressure. block()
     * releases the lock when the closure returns/throws; the TTL is only the
     * crash-safety lease. Laravel's Lock contract has no renew(), so a hold
     * must finish before the TTL expires: every remote operation (batch
     * fetch, auto base-game fetch, cover download) is deadline-guarded
     * (SYNC_LOCK_TTL - SYNC_HOLD_MARGIN_SECONDS), and unfinished ids
     * continue under a fresh lock acquisition per slice — mutual exclusion is
     * preserved for every hold, never lapsing mid-flight.
     */
    private const SYNC_LOCK_TTL = 600;

    /**
     * Worst-case duration of the longest remote-op chain that can begin at a
     * passing deadline check and still finish inside the lease: the batch's
     * fetchThing, then the first item's first remote operation — the guard
     * leaves that one unchecked so that a slice always progresses — which is
     * a nested base-game fetch or a cover download.
     *
     * A fetchThing that waits out rate limits is the long one: up to 16s of
     * widened spacing, 3 attempts x 30s, two 5s cache-miss sleeps and two
     * rate-limit waits of 60s, about 236s. The nested fetch does not wait
     * out rate limits (see fetchAndUpsertBaseGame): 2s + 90s + 10s, about
     * 102s. A cover download is about 30s. 236 + 102, and 18s of slack.
     */
    private const SYNC_HOLD_MARGIN_SECONDS = 360;

    /**
     * How many per-item error lines are persisted into
     * BggSyncLog.error_message when a slice ends with failures (M074).
     */
    private const MAX_PERSISTED_ITEM_ERRORS = 5;

    /**
     * BGG's own statistics. They move on their own — a rating, a rank, a vote
     * count — on nearly every game every week, so they are written without
     * counting as a content change.
     *
     * @var list<string>
     */
    private const DRIFTING_STATISTICS = [
        'bgg_average_rating',
        'bgg_bayes_average',
        'bgg_rank',
        'bgg_users_rated',
        'bgg_average_weight',
    ];

    /**
     * Media custom property recording the BGG URL a cover came from.
     */
    private const COVER_SOURCE_URL = 'bgg_image_url';

    /**
     * BGG link types carried as taxonomy relations, by relation name.
     *
     * @var array<string, class-string<GameSystemCategory|GameSystemMechanic|GameSystemFamily|GameSystemDesigner|GameSystemPublisher>>
     */
    /**
     * Taxonomy terms found so far in the current run, by class and lookup
     * key. See taxonomyTerm().
     *
     * @var array<string, Model>
     */
    private array $taxonomyTerms = [];

    private const TAXONOMY = [
        'categories' => GameSystemCategory::class,
        'mechanics' => GameSystemMechanic::class,
        'families' => GameSystemFamily::class,
        'designers' => GameSystemDesigner::class,
        'publishers' => GameSystemPublisher::class,
    ];

    private BggClient $client;

    private BggXmlParser $parser;

    private int $batchSize;

    public function __construct(BggClient $client, BggXmlParser $parser, int $batchSize = 20)
    {
        $this->client = $client;
        $this->parser = $parser;
        $this->batchSize = $batchSize;
    }

    /**
     * Sync GameSystem records from BGG for the given IDs.
     *
     * Creates a BggSyncLog, fetches data in batches, parses XML, upserts
     * GameSystem records with all taxonomy, and returns a summary.
     *
     * @param  array<int, int>  $bggIds
     */
    public function syncGameSystems(array $bggIds): SyncResult
    {
        $this->taxonomyTerms = [];
        $remaining = array_values($bggIds);
        $merged = SyncResult::empty();

        do {
            // One bounded lock hold per slice. Waiting up to 60s covers a short
            // in-flight sync; longer contention surfaces as a
            // LockTimeoutException, and the job's backoff re-enters this wait —
            // preferable to racing.
            /** @var array{result: SyncResult, processed: array<int, int>, remaining: array<int, int>} $slice */
            $slice = Cache::lock('bgg:sync', self::SYNC_LOCK_TTL)
                ->block(60, fn (): array => $this->doSyncGameSystems($remaining, $this->holdDeadline()));

            $merged = $merged->merge($slice['result']);
            $processed = $slice['processed'];
            $remaining = $slice['remaining'];

            if ($remaining !== [] && $processed === []) {
                // Deadline math makes this unreachable (each hold starts with a
                // fresh, positive budget), but a zero-progress slice would loop
                // forever — fail loud instead of hanging the worker.
                throw new \LogicException('BGG sync slice made no progress; refusing to loop.');
            }

            if ($remaining !== []) {
                Log::info('BGG sync: lock budget reached — continuing '.count($remaining).' id(s) under a fresh lock hold');
            }
        } while ($remaining !== []);

        return $merged;
    }

    /**
     * Deadline for the current lock hold: a hold stops before starting a
     * batch that could cross it, guaranteeing release inside the TTL.
     * Protected so tests can force slice boundaries with an expired deadline.
     */
    protected function holdDeadline(): CarbonInterface
    {
        return now()->addSeconds(self::SYNC_LOCK_TTL - self::SYNC_HOLD_MARGIN_SECONDS);
    }

    /**
     * Runs one bounded lock-held slice. Stops before starting a batch that
     * would cross $deadline (never mid-batch), reporting the processed and
     * remaining ID lists so syncGameSystems() can continue under a fresh
     * hold. The BggSyncLog row reflects only the ids this slice attempted.
     *
     * @param  array<int, int>  $bggIds
     * @return array{result: SyncResult, processed: array<int, int>, remaining: array<int, int>}
     */
    private function doSyncGameSystems(array $bggIds, CarbonInterface $deadline): array
    {
        // Early return for empty input
        if ($bggIds === []) {
            $log = BggSyncLog::create([
                'status' => 'success',
                'bgg_ids' => [],
                'items_synced' => 0,
                'items_failed' => 0,
                'started_at' => now(),
                'completed_at' => now(),
            ]);

            Log::info('BGG sync completed: 0 items (empty batch)');

            return ['result' => SyncResult::empty(), 'processed' => [], 'remaining' => []];
        }

        $log = BggSyncLog::create([
            'status' => 'running',
            'bgg_ids' => $bggIds,
            'started_at' => now(),
        ]);

        $synced = 0;
        $failed = 0;
        $errors = [];
        $unfetched = 0;
        $discoveredExpansionIds = [];
        $batchesDone = 0;
        $work = SyncWork::empty();
        // Requested ids already seen in parsed responses. BGG omits unknown/
        // deleted ids from responses, so slice boundaries are reconciled by
        // id set, not response position — an id BGG never returns must not be
        // re-queued forever.
        $accountedIds = [];

        try {
            assert($this->batchSize > 0, 'Batch size must be positive');
            $chunks = array_chunk($bggIds, $this->batchSize);
            $chunkCount = count($chunks);
            $deadlineReached = false;

            foreach ($chunks as $batchIndex => $batch) {
                // Hold-budget guard: stop BEFORE a batch that could cross the
                // deadline so the lock is released cleanly, never expired.
                if ($batchesDone > 0 && now()->greaterThanOrEqualTo($deadline)) {
                    $deadlineReached = true;
                    break;
                }

                Log::info('BGG sync: fetching batch '.($batchIndex + 1)."/{$chunkCount}", [
                    'ids' => $batch,
                ]);

                try {
                    // A sync has the time a rate limit asks for, and would
                    // lose every batch after a refused one without it.
                    $xmlString = $this->client->fetchThing($batch, waitForRateLimit: true);
                } catch (BggApiException $e) {
                    if (! $e->isRateLimited()) {
                        throw $e;
                    }

                    // BGG kept refusing after the client's own waits. Asking
                    // again with the next batch would be refused the same
                    // way, so the run ends here. This batch and every batch
                    // after it count as not synced, so the log row says how
                    // much of the run was lost.
                    $unfetched = count(array_merge(...array_slice($chunks, $batchIndex)));
                    $failed += $unfetched;
                    $errors[] = "BGG rate limited the request even after waiting: {$unfetched} id(s) not fetched, from batch ".($batchIndex + 1)." of {$chunkCount}.";

                    throw $e;
                }
                $items = $this->parser->parseItems($xmlString);

                foreach ($items as $parsed) {
                    // One-shot remote-op guard for this item. The first remote
                    // op of a slice is exempt so every slice makes progress
                    // even when the deadline is already past (unreachable in
                    // production — holdDeadline() is always fresh); after the
                    // first use the guard enforces the live deadline for every
                    // remote operation, including the recursive base-game
                    // fetch and cover downloads inside upsertGameSystem().
                    $exempt = $accountedIds === [];
                    $guard = function () use ($deadline, &$exempt): void {
                        if (! $exempt && now()->greaterThanOrEqualTo($deadline)) {
                            throw new BggSyncSliceDeadlineReached;
                        }
                        $exempt = false;
                    };

                    try {
                        $itemTally = new BggSyncTally;
                        $this->withinSavepointIfNeeded(fn (): GameSystem => $this->upsertGameSystem($parsed, $guard, $itemTally));
                        $work = $work->merge($itemTally->snapshot());
                        $synced++;

                        if (is_int($parsed['bgg_id'] ?? null)) {
                            $accountedIds[$parsed['bgg_id']] = true;
                        }

                        // Collect discovered expansion IDs
                        if (($parsed['expansion_ids'] ?? null) !== null && $parsed['expansion_ids'] !== [] && is_array($parsed['expansion_ids'])) {
                            $discoveredExpansionIds = array_merge($discoveredExpansionIds, $parsed['expansion_ids']);
                        }
                    } catch (BggSyncSliceDeadlineReached) {
                        // The interrupted item is retried under the next hold —
                        // its partial DB writes are safe to redo (idempotent
                        // upserts). Do not count it as failed.
                        $deadlineReached = true;
                        break;
                    } catch (\Throwable $e) {
                        $failed++;
                        $bggIdStr = to_string_id($parsed['bgg_id'] ?? null);
                        $errorMsg = "Failed to upsert bgg_id={$bggIdStr}: {$e->getMessage()}";
                        $errors[] = $errorMsg;
                        Log::error("BGG sync: {$errorMsg}");
                    }
                }

                if ($deadlineReached) {
                    break;
                }

                $batchesDone++;
            }

            // On a deadline trip, only ids BGG has NOT yet returned for this
            // request set continue under the next hold. Normal completion
            // treats unreturned ids as terminal (nothing left to fetch).
            $processed = $deadlineReached
                ? array_values(array_filter($bggIds, fn (int $id): bool => isset($accountedIds[$id])))
                : $bggIds;
            $remaining = $deadlineReached
                ? array_values(array_filter($bggIds, fn (int $id): bool => ! isset($accountedIds[$id])))
                : [];

            // Per-item failure summary (M074): the Nov 2 weekly-sync
            // failure left error_message EMPTY — the item errors lived
            // only in container output destroyed at the next deploy.
            // Persist the first few so a red weekly row is root-causeable
            // from the BGG Sync Log admin resource alone.
            $log->update([
                'status' => 'success',
                'bgg_ids' => $processed,
                'items_synced' => $synced,
                'items_failed' => $failed,
                'error_message' => $failed > 0 ? self::summarizeItemErrors($errors) : null,
                'completed_at' => now(),
            ]);

            Log::info("BGG sync completed: {$synced} synced, {$failed} failed"
                ." — {$work->created} new, {$work->contentChanged} changed, {$work->statisticsChanged} statistics only,"
                ." {$work->unchanged} unchanged; covers {$work->coversDownloaded} downloaded, {$work->coversKept} kept"
                .($remaining === [] ? '' : ' (partial — '.count($remaining).' id(s) continue under a fresh lock hold)'),
                $work->toArray());

            // Aggregate alertable signal (M075): the per-item Log::error
            // lines above each land as separate alertable_errors rows
            // (deduped by message hash), so a failing weekly sync shows up
            // fragmented with no count rollup. ONE structured WARNING at
            // finalization gives the digest a single aggregate line whose
            // occurrences count repeats. Degraded success — the command
            // still exits success by design, hence WARNING, not ERROR.
            if ($failed > 0) {
                Log::warning('bgg.sync.items_failed', [
                    'failed' => $failed,
                    'synced' => $synced,
                    'remaining' => count($remaining),
                ]);
            }

            return [
                'result' => new SyncResult(
                    synced: $synced,
                    failed: $failed,
                    errors: $errors,
                    discoveredExpansionIds: array_values(array_unique(array_filter($discoveredExpansionIds, fn (mixed $v) => is_int($v)))),
                    work: $work,
                ),
                'processed' => $processed,
                'remaining' => $remaining,
            ];

        } catch (\Throwable $e) {
            $log->update([
                'status' => 'failed',
                'bgg_ids' => array_values(array_filter($bggIds, fn (int $id): bool => isset($accountedIds[$id]))),
                'items_synced' => $synced,
                'items_failed' => $failed,
                'error_message' => $e->getMessage().($unfetched === 0 ? '' : sprintf('\n%d id(s) not fetched after this refusal.', $unfetched)),
                'completed_at' => now(),
            ]);

            Log::error("BGG sync failed: {$e->getMessage()}", $unfetched === 0 ? [] : ['ids_not_fetched' => $unfetched]);

            throw $e;
        }
    }

    /**
     * Compact, persisted form of a slice's per-item errors: first
     * MAX_PERSISTED_ITEM_ERRORS lines (each already
     * "Failed to upsert bgg_id=N: <message>"), one per line, with an
     * overflow count line when truncated. TEXT column, so no hard
     * length clamp is needed — only the count of lines is bounded.
     *
     * @param  list<string>  $errors
     */
    private static function summarizeItemErrors(array $errors): string
    {
        $shown = array_slice($errors, 0, self::MAX_PERSISTED_ITEM_ERRORS);

        $summary = implode("\n", $shown);

        if (count($errors) > count($shown)) {
            $summary .= sprintf("\n(+ %d more)", count($errors) - count($shown));
        }

        return $summary;
    }

    /**
     * Upsert a single GameSystem from parsed BGG data.
     *
     * Writes only what changed. A new system, a changed attribute, a changed
     * taxonomy link or a replaced cover is a content change: one save with
     * model events, so caches, sitemaps and IndexNow see it. BGG's drifting
     * statistics (ratings, rank, votes, weight) are written without events
     * and without moving updated_at: they move every week on nearly every
     * game and are not a page update. A system BGG still describes the same
     * way gets nothing but its check stamp. Until 2026-12 every weekly run
     * saved all ~2,200 rows with events and recreated every cover.
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(): void)|null  $guard  Deadline guard invoked before every remote operation
     */
    private function upsertGameSystem(array $data, ?callable $guard = null, ?BggSyncTally $tally = null): GameSystem
    {
        $tally ??= new BggSyncTally;

        // Generate a slug that won't collide with existing entries.

        // BGG has different entries with identical names (e.g., multiple
        // "Italy (fan expansion for Ticket to Ride)" with different bgg_ids).
        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $bggId = is_int($data['bgg_id'] ?? null) ? $data['bgg_id'] : 0;
        $slug = $this->resolveSlug($name, $bggId);

        $values = [
            'name' => ['en' => $data['name']],
            'slug' => $slug,
            'description' => ['en' => $data['description']],
            'type' => $data['bgg_type'],
            'bgg_type' => $data['bgg_type'],
            'year_released' => $data['year_released'],
            'min_players' => $data['min_players'],
            'max_players' => $data['max_players'],
            'average_play_time' => $data['average_play_time'],
            'age_rating' => is_int($d = $data['age_rating'] ?? null) || is_string($d) ? (string) $d : null,
            'thumbnail_url' => $data['thumbnail_url'],
            'bgg_average_rating' => $data['bgg_average_rating'],
            'bgg_bayes_average' => $data['bgg_bayes_average'],
            'bgg_rank' => $data['bgg_rank'],
            'bgg_users_rated' => $data['bgg_users_rated'],
            'bgg_average_weight' => $data['bgg_average_weight'],
            'bgg_last_synced_at' => now(),
        ];

        // Duplicate consolidation: when the base slug is taken by a
        // different bgg_id carrying the same name, this is a BGG duplicate
        // — mark the new entry as a duplicate of that row (or of that row's
        // canonical, keeping the chain flat). Slug collisions between
        // genuinely different names transliterate to different slugs, so
        // the name check guards against transliteration collisions.
        $collision = GameSystem::query()
            ->where('slug', Str::slug($name))
            ->where('bgg_id', '!=', $bggId)
            ->first();

        if ($collision !== null && $collision->getTranslation('name', 'en') === $name) {
            $values['canonical_game_system_id'] = $collision->canonical_game_system_id ?? $collision->id;
        }

        // Resolve base game for expansions — before the write, so that a new
        // or changed link is part of this item's single content decision.
        if ($data['base_game_bgg_id'] !== null) {
            $baseGame = GameSystem::where('bgg_id', $data['base_game_bgg_id'])->first();
            if ($baseGame !== null) {
                $values['base_game_id'] = $baseGame->getKey();
            } else {
                Log::info('BGG sync: base game not in catalog, auto-fetching', [
                    'base_game_bgg_id' => $data['base_game_bgg_id'],
                    'expansion_bgg_id' => $data['bgg_id'],
                ]);
                // Remote op: a full fetchThing can cost up to ~102s — never
                // start it past the hold deadline.
                if ($guard !== null) {
                    $guard();
                }
                $baseGame = $this->fetchAndUpsertBaseGame(is_int($data['base_game_bgg_id']) ? $data['base_game_bgg_id'] : 0, $guard, $tally);
                if ($baseGame !== null) {
                    $values['base_game_id'] = $baseGame->getKey();
                    Log::info('BGG sync: auto-fetched missing base game for expansion', [
                        'base_game_bgg_id' => $data['base_game_bgg_id'],
                        'base_game_name' => $baseGame->getTranslation('name', 'en'),
                        'expansion_bgg_id' => $data['bgg_id'],
                    ]);
                }
            }
        }

        $isNew = false;
        $gameSystem = GameSystem::query()->where('bgg_id', $bggId)->first();

        if ($gameSystem === null) {
            $gameSystem = GameSystem::create(['bgg_id' => $bggId, ...$values]);
            $isNew = true;
            $tally->created++;
        } else {
            $gameSystem->fill($values);
        }

        // Sync taxonomy relationships
        $taxonomyChanged = false;

        foreach (self::TAXONOMY as $relation => $modelClass) {
            $names = is_array($data[$relation] ?? null) ? $data[$relation] : [];
            $changes = $this->syncTaxonomy($gameSystem, $relation, $modelClass, $names);
            $taxonomyChanged = $taxonomyChanged || array_filter($changes) !== [];
        }

        // Cover image via MediaLibrary. BGG's image name (…/pic9156909.png)
        // identifies the image for as long as BGG serves it: an unchanged,
        // present cover is kept — re-downloading it recreated the media row
        // every week, giving every variant a new URL.
        $coverReplaced = false;
        $imageUrl = is_string($data['image_url'] ?? null) ? $data['image_url'] : '';

        if ($imageUrl !== '') {
            if ($this->coverIsCurrent($gameSystem, $imageUrl)) {
                $tally->coversKept++;
            } else {
                // Remote op: the image download must not start past the hold
                // deadline. Guard BEFORE clearing the collection so a deferred
                // retry keeps the previous cover instead of leaving it empty.
                if ($guard !== null) {
                    $guard();
                }
                try {
                    $gameSystem->clearMediaCollection('cover');
                    $gameSystem->addMediaFromUrl($imageUrl)
                        ->withCustomProperties([self::COVER_SOURCE_URL => $imageUrl])
                        ->toMediaCollection('cover');
                    $coverReplaced = true;
                    $tally->coversDownloaded++;
                } catch (\Throwable $e) {
                    Log::warning("BGG sync: failed to download cover image for bgg_id={$bggId}: {$e->getMessage()}");
                }
            }
        }

        if ($isNew) {
            return $gameSystem;
        }

        ['content' => $content, 'statistics' => $statistics] = $this->changedAttributes($gameSystem);

        if ($coverReplaced || $taxonomyChanged || $content !== []) {
            // One save with model events, whether attributes, links or only
            // the cover moved.
            if ($content !== []) {
                $gameSystem->save();
            } else {
                $gameSystem->touch();
            }

            $tally->contentChanged++;

            return $gameSystem;
        }

        $this->writeWithoutContentChange($gameSystem, $statistics);

        if ($statistics !== []) {
            $tally->statisticsChanged++;
        } else {
            $tally->unchanged++;
        }

        return $gameSystem;
    }

    /**
     * Find or create a taxonomy term, remembering it for the rest of the
     * run. The same handful of terms sits on thousands of games; looking each
     * one up again per game was most of the sync's remaining database round
     * trips.
     *
     * @param  class-string<GameSystemCategory|GameSystemMechanic|GameSystemFamily|GameSystemDesigner|GameSystemPublisher>  $modelClass
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     */
    private function taxonomyTerm(string $modelClass, array $attributes, array $values): Model
    {
        $key = $modelClass.'|'.json_encode($attributes);

        if (! isset($this->taxonomyTerms[$key])) {
            $this->taxonomyTerms[$key] = $modelClass::firstOrCreate($attributes, $values);
        }

        return $this->taxonomyTerms[$key];
    }

    /**
     * Run one item's writes so a failure cannot poison an enclosing
     * transaction. updateOrCreate used to buy that with a savepoint; the
     * upsert no longer goes through it, and without this a single bad item
     * would fail every later item in the same transaction. Outside a
     * transaction nothing is opened: the weekly run pays no extra
     * BEGIN/COMMIT per game.
     *
     * @param  \Closure(ConnectionInterface=): mixed  $scope
     */
    private function withinSavepointIfNeeded(\Closure $scope): mixed
    {
        $connection = GameSystem::query()->getConnection();

        if ($connection->transactionLevel() === 0) {
            return $scope();
        }

        return $connection->transaction($scope);
    }

    /**
     * Attributes whose incoming value differs from the stored one, split into
     * content and BGG's own statistics. Translatable attributes are compared
     * by their decoded value: the translatable trait always rewrites them as
     * compact JSON, which never equals the text a jsonb column returns.
     *
     * @return array{content: list<string>, statistics: list<string>}
     */
    private function changedAttributes(GameSystem $gameSystem): array
    {
        $content = [];
        $statistics = [];

        foreach ($gameSystem->getDirty() as $attribute => $value) {
            if ($attribute === 'bgg_last_synced_at') {
                continue;
            }

            $stored = $gameSystem->getOriginal($attribute);

            if ($gameSystem->isTranslatableAttribute($attribute)
                && is_string($value)
                && is_string($stored)
                && json_decode($value, true) === json_decode($stored, true)) {
                continue;
            }

            if (in_array($attribute, self::DRIFTING_STATISTICS, true)) {
                $statistics[] = $attribute;
            } else {
                $content[] = $attribute;
            }
        }

        return ['content' => $content, 'statistics' => $statistics];
    }

    /**
     * Persist the check stamp and BGG's drifting statistics without model
     * events and without moving updated_at: nothing a visitor, a sitemap or
     * a search engine can tell apart changed.
     *
     * @param  list<string>  $statistics
     */
    private function writeWithoutContentChange(GameSystem $gameSystem, array $statistics): void
    {
        $values = ['bgg_last_synced_at' => $gameSystem->getAttributes()['bgg_last_synced_at']];

        foreach ($statistics as $attribute) {
            $values[$attribute] = $gameSystem->getAttributes()[$attribute];
        }

        // toBase(): Eloquent's own update() would add updated_at.
        GameSystem::query()->whereKey($gameSystem->getKey())->toBase()->update($values);

        $gameSystem->syncOriginal();
    }

    /**
     * Whether the stored cover already is the image BGG serves: the same BGG
     * image name, and the file still present. A missing file is fetched
     * again; absent image variants are not — regenerating them is the media
     * library's job, not a reason to download.
     */
    private function coverIsCurrent(GameSystem $gameSystem, string $imageUrl): bool
    {
        $cover = $gameSystem->getFirstMedia('cover');
        $served = $this->imageIdentity($imageUrl);

        if ($cover === null || $served === null) {
            return false;
        }

        // Covers downloaded before the URL was recorded carry it as their
        // file name — the media library names a downloaded file after the
        // URL's last path segment.
        $recorded = $cover->getCustomProperty(self::COVER_SOURCE_URL);
        $known = is_string($recorded) ? $this->imageIdentity($recorded) : mb_strtolower($cover->file_name);

        return $known === $served
            && Storage::disk($cover->disk)->exists($cover->getPathRelativeToRoot());
    }

    /**
     * The lower-cased name BGG gives an image in its URL, or null for a URL
     * without one.
     */
    private function imageIdentity(string $imageUrl): ?string
    {
        $path = parse_url($imageUrl, PHP_URL_PATH);

        if (! is_string($path)) {
            return null;
        }

        $name = mb_strtolower(basename(urldecode($path)));

        return $name === '' ? null : $name;
    }

    /**
     * Search BGG for board games matching a query.
     *
     * Returns lightweight results (id, name, year, type) without statistics.
     * Exposed for the admin ticket UI so it doesn't wire client→parser directly.
     *
     * @return array<int, array{bgg_id: int, name: string, year_released: int|null, bgg_type: string}>
     */
    public function search(string $query): array
    {
        $normalized = trim($query);

        // BGG responses are effectively immutable and every live call pays the
        // client's 2s rate-limit throttle (plus 202-retry sleeps) — repeated
        // admin searches of the same term must hit the cache instead.
        $cacheKey = 'bgg:search:'.hash('xxh128', mb_strtolower($normalized));

        /** @var array<int, array{bgg_id: int, name: string, year_released: int|null, bgg_type: string}> $results */
        $results = Cache::remember($cacheKey, now()->addDays(7),
            fn () => $this->parser->parseSearchResults($this->client->search($normalized)));

        return $results;
    }

    /**
     * Fetch a preview of a single BGG thing without upserting it.
     *
     * Returns the full parsed item data for display, or null if not found.
     * Exposed for the admin ticket UI's preview-before-sync flow.
     *
     * @return array<string, mixed>|null
     */
    public function previewGameSystem(int $bggId): ?array
    {
        // Same caching rationale as search(): BGG thing data is immutable and
        // the admin preview flow re-fetches the same id repeatedly while a
        // ticket is being vetted.
        /** @var array<string, mixed>|null $preview */
        $preview = Cache::remember("bgg:thing:{$bggId}", now()->addDays(30),
            function () use ($bggId): ?array {
                $items = $this->parser->parseItems($this->client->fetchThing([$bggId]));

                return $items[0] ?? null;
            });

        return $preview;
    }

    /**
     * Resolve a unique slug for the game system.
     *
     * BGG has duplicate names across different bgg_ids (e.g., multiple
     * "Italy (fan expansion for Ticket to Ride)" entries). If the base
     * slug is already taken by a different bgg_id, append the bgg_id.
     */
    private function resolveSlug(string $name, int $bggId): string
    {
        $baseSlug = Str::slug($name);

        // Some BGG titles (e.g. non-latin scripts) slugify to an empty string,
        // which would produce an unroutable game system. Fall back to an
        // id-based slug, then run it through the normal collision check below —
        // early-returning here would bypass reconciliation and could throw a
        // unique-constraint violation inside upsertGameSystem() if the fallback
        // slug already belongs to another record.
        if ($baseSlug === '') {
            $baseSlug = 'game-system-'.$bggId;
        }

        $existing = GameSystem::where('slug', $baseSlug)->first();

        // No conflict, or already ours from a previous sync
        if ($existing === null || $existing->bgg_id === $bggId) {
            return $baseSlug;
        }

        // Collision — append bgg_id to disambiguate
        return $baseSlug.'-'.$bggId;
    }

    /**
     * Fetch a missing base game from BGG and upsert it into the catalog.
     *
     * Used when an expansion references a base game that hasn't been synced yet.
     * Returns the created/updated GameSystem, or null if the fetch fails.
     */
    private function fetchAndUpsertBaseGame(int $bggId, ?callable $guard = null, ?BggSyncTally $tally = null): ?GameSystem
    {
        try {
            Log::info('BGG sync: fetching missing base game from BGG', [
                'base_game_bgg_id' => $bggId,
            ]);

            // Not waiting out a rate limit here. This fetch can be the one
            // remote operation the deadline guard lets start unchecked, and
            // the hold's margin covers it only while it stays short (see
            // SYNC_HOLD_MARGIN_SECONDS). A refused fetch is logged, and the
            // expansion is synced without its base game.
            $xmlString = $this->client->fetchThing([$bggId]);
            $items = $this->parser->parseItems($xmlString);

            if ($items === []) {
                Log::warning('BGG sync: base game not found on BGG', [
                    'base_game_bgg_id' => $bggId,
                ]);

                return null;
            }

            return $this->upsertGameSystem($items[0], $guard, $tally);
        } catch (BggSyncSliceDeadlineReached $e) {
            // Control-flow: the deadline guard tripped inside the nested
            // upsert — propagate to the slice loop, do not swallow as a
            // failed base-game fetch.
            throw $e;
        } catch (\Throwable $e) {
            Log::error('BGG sync: failed to auto-fetch base game', [
                'base_game_bgg_id' => $bggId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Sync a taxonomy relationship: firstOrCreate each name, then sync the IDs.
     *
     * Returns the pivot changes the sync made (empty when the links already
     * matched), so the caller can tell a new or removed link from an
     * unchanged one.
     *
     * @param  class-string<GameSystemCategory|GameSystemMechanic|GameSystemFamily|GameSystemDesigner|GameSystemPublisher>  $modelClass
     * @param  array<string, mixed>  $names
     * @return array<string, array<int, mixed>>
     */
    private function syncTaxonomy(GameSystem $gameSystem, string $relation, string $modelClass, array $names): array
    {
        $models = [];

        foreach ($names as $name) {
            if (! is_string($name)) {
                continue;
            }
            // Resolve by slug, not name: BGG ships punctuation/case variants
            // ("Game: The King is Dead" vs "Game The King Is Dead") that
            // slug identically — a name-keyed firstOrCreate inserts a second
            // row with a duplicate slug and dies on the unique index (23505,
            // surfaced 2026-11-04 once the auth outage stopped masking it).
            // Slug-resolution maps variants onto the existing row, keeping
            // taxonomy rows stable across BGG name edits.
            $slug = Str::slug($name);
            $models[] = $slug !== ''
                ? $this->taxonomyTerm($modelClass, ['slug' => $slug], ['name' => $name])
                : $this->taxonomyTerm($modelClass, ['name' => $name], ['name' => $name]);
        }

        $relationQuery = match ($relation) {
            'categories' => $gameSystem->categories(),
            'mechanics' => $gameSystem->mechanics(),
            'families' => $gameSystem->families(),
            'designers' => $gameSystem->designers(),
            'publishers' => $gameSystem->publishers(),
            default => throw new \InvalidArgumentException("Unknown BGG taxonomy relation [{$relation}]."),
        };

        return $relationQuery->sync($models);
    }
}
