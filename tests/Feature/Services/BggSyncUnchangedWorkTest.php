<?php

use App\Models\GameSystem;
use App\Services\BggClient;
use App\Services\BggSyncService;
use App\Services\BggXmlParser;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Helpers\FakeCoverDownloader;

/**
 * The weekly sync re-reads every game system from BGG. When BGG's data has
 * not changed it must leave the row, its cover, its caches and its
 * search-engine announcements alone: all of those were rebuilt every Monday
 * for every game (observed 2026-12-06: 2,208 covers recreated, every image
 * URL changed, every game's caches dropped and announced as updated).
 */
beforeEach(function () {
    config(['media-library.media_downloader' => FakeCoverDownloader::class]);
    FakeCoverDownloader::reset();
    Storage::fake(config('media-library.disk_name'));
    $this->travelTo('2026-12-07 03:00:00');

    // One fake for the whole test: a second Http::fake() would stack behind
    // the first and keep answering with the first week's document.
    $this->bggResponses = [];
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'boardgamegeek.com')) {
            /** @var list<string> $responses */
            $responses = $this->bggResponses;

            return Http::response(array_shift($responses) ?? '', 200, ['Content-Type' => 'application/xml']);
        }

        return Http::response('', 404);
    });
});

afterEach(function () {
    $this->travelBack();
});

function unchangedWorkService(): BggSyncService
{
    return new BggSyncService(
        new BggClient(
            baseUrl: 'https://boardgamegeek.com/xmlapi2',
            token: 'test-token',
            rateLimitSeconds: 0,
            maxRetries: 3,
            retrySleepSeconds: 0,
        ),
        new BggXmlParser,
        20,
    );
}

/**
 * The Gloomhaven fixture with optional literal replacements.
 *
 * @param  array<string, string>  $replace
 */
function unchangedWorkXml(array $replace = []): string
{
    $xml = file_get_contents(fixture_path('bgg-gloomhaven.xml'));
    assert(is_string($xml));

    return strtr($xml, $replace);
}

/**
 * One BGG response document holding the items of several fixture documents.
 *
 * @param  array<int, string>  $documents
 */
function unchangedWorkBatch(array $documents): string
{
    $items = array_map(
        fn (string $document): string => (string) preg_replace('/^.*?<items\b[^>]*>(.*)<\/items>\s*$/s', '$1', $document),
        $documents,
    );

    return '<items>'.implode('', $items).'</items>';
}

function unchangedWorkGame(): GameSystem
{
    return GameSystem::query()->where('bgg_id', 174430)->firstOrFail();
}

function unchangedWorkCoverDisk(): Filesystem
{
    return Storage::disk(config('media-library.disk_name'));
}

it('keeps the cover while BGG serves the same image', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);
    $cover = unchangedWorkGame()->getFirstMedia('cover');
    expect($cover)->not->toBeNull()
        ->and($cover->file_name)->toBe('original-image.jpg');

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkXml()];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    expect(unchangedWorkGame()->getFirstMedia('cover')->id)->toBe($cover->id)
        ->and(unchangedWorkGame()->getMedia('cover'))->toHaveCount(1)
        ->and(FakeCoverDownloader::downloaded())->toHaveCount(1)
        ->and($result->work->coversKept)->toBe(1)
        ->and($result->work->coversDownloaded)->toBe(0);
});

it('replaces the cover and treats it as a content change when BGG serves a different image', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);
    $coverId = unchangedWorkGame()->getFirstMedia('cover')->id;

    $saved = 0;
    GameSystem::saved(function () use (&$saved): void {
        $saved++;
    });

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkXml(['original-image.jpg' => 'original-image-v2.jpg'])];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    $cover = unchangedWorkGame()->getFirstMedia('cover');

    expect($cover->id)->not->toBe($coverId)
        ->and($cover->file_name)->toBe('original-image-v2.jpg')
        ->and(unchangedWorkGame()->getMedia('cover'))->toHaveCount(1)
        ->and(FakeCoverDownloader::downloaded())->toHaveCount(2)
        // A new hero image means the public page changed: caches and announcements follow.
        ->and(unchangedWorkGame()->updated_at->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($saved)->toBe(1)
        ->and($result->work->coversDownloaded)->toBe(1)
        ->and($result->work->contentChanged)->toBe(1);
});

it('downloads the cover again when the stored file has gone missing', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);
    $cover = unchangedWorkGame()->getFirstMedia('cover');
    unchangedWorkCoverDisk()->delete($cover->getPathRelativeToRoot());

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkXml()];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    $replacement = unchangedWorkGame()->getFirstMedia('cover');

    expect(FakeCoverDownloader::downloaded())->toHaveCount(2)
        ->and($replacement)->not->toBeNull()
        ->and(unchangedWorkCoverDisk()->exists($replacement->getPathRelativeToRoot()))->toBeTrue()
        ->and($result->work->coversDownloaded)->toBe(1);
});

it('leaves an unchanged game system alone apart from the check stamp', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);
    $coverId = unchangedWorkGame()->getFirstMedia('cover')->id;
    $updatedAt = unchangedWorkGame()->updated_at->toDateTimeString();

    $saved = 0;
    GameSystem::saved(function () use (&$saved): void {
        $saved++;
    });
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkXml()];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    $game = unchangedWorkGame();

    expect($game->updated_at->toDateTimeString())->toBe($updatedAt)
        ->and($game->bgg_last_synced_at->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($game->getFirstMedia('cover')->id)->toBe($coverId)
        ->and($game->categories)->toHaveCount(4)
        ->and($saved)->toBe(0)
        ->and($result->work->unchanged)->toBe(1)
        ->and($result->work->contentChanged)->toBe(0)
        ->and($result->work->statisticsChanged)->toBe(0)
        ->and($result->work->coversKept)->toBe(1);

    // Apart from the sync's own log, the only write is the check stamp on this one row.
    $writes = array_values(array_filter($writes, fn (string $sql): bool => ! str_contains($sql, 'bgg_sync_logs')));

    expect($writes)->toHaveCount(1)
        ->and($writes[0])->toBe('update "game_systems" set "bgg_last_synced_at" = ? where "game_systems"."id" = ?');
});

it('writes statistic drift without treating it as a content change', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);
    $updatedAt = unchangedWorkGame()->updated_at->toDateTimeString();

    $saved = 0;
    GameSystem::saved(function () use (&$saved): void {
        $saved++;
    });

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkXml([
        '<usersrated value="43210"/>' => '<usersrated value="43217"/>',
        '<average value="8.71"/>' => '<average value="8.72"/>',
    ])];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    $game = unchangedWorkGame();

    expect($game->bgg_users_rated)->toBe(43217)
        ->and($game->bgg_average_rating)->toBe('8.72')
        ->and($game->bgg_last_synced_at->toDateTimeString())->toBe('2026-12-14 03:00:00')
        // Ratings move every week on almost every game: that is not a page update.
        ->and($game->updated_at->toDateTimeString())->toBe($updatedAt)
        ->and($saved)->toBe(0)
        ->and($result->work->statisticsChanged)->toBe(1)
        ->and($result->work->contentChanged)->toBe(0)
        ->and($result->work->unchanged)->toBe(0);
});

it('saves with observers exactly once when content changes', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);

    $saved = 0;
    GameSystem::saved(function () use (&$saved): void {
        $saved++;
    });

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkXml(['<yearpublished value="2017"/>' => '<yearpublished value="2018"/>'])];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    expect(unchangedWorkGame()->year_released)->toBe(2018)
        ->and(unchangedWorkGame()->updated_at->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($saved)->toBe(1)
        ->and($result->work->contentChanged)->toBe(1);
});

it('counts a new taxonomy link as a content change', function () {
    $this->bggResponses = [unchangedWorkXml()];
    unchangedWorkService()->syncGameSystems([174430]);

    $saved = 0;
    GameSystem::saved(function () use (&$saved): void {
        $saved++;
    });

    $this->travelTo('2026-12-14 03:00:00');
    $extra = '<link type="boardgamecategory" id="1020" value="Exploration"/>';
    $this->bggResponses = [str_replace($extra, $extra.'<link type="boardgamecategory" id="2660" value="Puzzle"/>', unchangedWorkXml())];
    $result = unchangedWorkService()->syncGameSystems([174430]);

    expect(unchangedWorkGame()->categories)->toHaveCount(5)
        ->and(unchangedWorkGame()->updated_at->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($saved)->toBe(1)
        ->and($result->work->contentChanged)->toBe(1);
});

it('looks each taxonomy term up once per run, not once per game', function () {
    $lookups = [];
    DB::listen(function ($query) use (&$lookups): void {
        // The term tables are plural; the pivot tables next to them are singular.
        if (preg_match('/^select .* from "game_system_(categories|mechanics|families|publishers|designers)"/', $query->sql) === 1) {
            $lookups[] = $query->sql;
        }
    });

    $gloomhaven = unchangedWorkXml();
    // Only the game's own name changes: the taxonomy links, including the
    // "Gloomhaven" family, stay identical so both games share fourteen terms.
    $brass = strtr($gloomhaven, ['174430' => '28720', 'type="primary" sortindex="1" value="Gloomhaven"' => 'type="primary" sortindex="1" value="Brass: Birmingham"', 'original-image.jpg' => 'brass.jpg']);
    $this->bggResponses = [unchangedWorkBatch([$gloomhaven, $brass])];
    $result = unchangedWorkService()->syncGameSystems([174430, 28720]);

    // 4 categories, 4 mechanics, 3 families, 1 designer and 2 publishers are
    // shared by both games: fourteen terms, looked up once each — not 28 times.
    expect($result->synced)->toBe(2)
        ->and($lookups)->toHaveCount(14)
        ->and(unchangedWorkGame()->categories)->toHaveCount(4)
        ->and(GameSystem::query()->where('bgg_id', 28720)->firstOrFail()->categories)->toHaveCount(4);
});

it('reports what the run did', function () {
    $this->bggResponses = [unchangedWorkXml()];
    $first = unchangedWorkService()->syncGameSystems([174430]);

    expect($first->synced)->toBe(1)
        ->and($first->work->created)->toBe(1)
        ->and($first->work->contentChanged)->toBe(0)
        ->and($first->work->coversDownloaded)->toBe(1);

    // The next week brings one game BGG already knows and one it does not: the
    // known one is unchanged, the new one is created, and the run says so.
    $gloomhaven = unchangedWorkXml();
    $brass = strtr($gloomhaven, [
        '174430' => '28720',
        'Gloomhaven' => 'Brass: Birmingham',
        'original-image.jpg' => 'brass.jpg',
    ]);

    $this->travelTo('2026-12-14 03:00:00');
    $this->bggResponses = [unchangedWorkBatch([$gloomhaven, $brass])];
    $second = unchangedWorkService()->syncGameSystems([174430, 28720]);

    expect($second->synced)->toBe(2)
        ->and($second->work->created)->toBe(1)
        ->and($second->work->unchanged)->toBe(1)
        ->and($second->work->coversDownloaded)->toBe(1)
        ->and($second->work->coversKept)->toBe(1)
        ->and(array_sum($second->work->toArray()) - $second->work->coversDownloaded - $second->work->coversKept)
        ->toBe($second->synced);
});
