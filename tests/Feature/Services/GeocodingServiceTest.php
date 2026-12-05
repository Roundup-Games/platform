<?php

namespace Tests\Feature\Services;

use App\Services\GeocodingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\CapturesLogRecords;

class GeocodingServiceTest extends TestCase
{
    use CapturesLogRecords;

    /** The only context keys the geocoder may log; none of them can carry a query, an address or a coordinate. */
    private const LOG_CONTEXT_KEYS = ['operation', 'waited_seconds', 'reason', 'status', 'curl_error', 'query_length'];

    private const CITY_SHAPE_KEYS = ['osm_type', 'osm_id', 'osm_class', 'wikidata_id', 'name', 'names', 'country_code', 'latitude', 'longitude'];

    private GeocodingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->service = new GeocodingService(
            baseUrl: 'https://nominatim.example.com',
            userAgent: 'TestAgent/1.0',
            cacheTtl: 3600,
            timeout: 5,
        );
    }

    // ── Geocode ────────────────────────────────────────

    #[Test]
    public function geocode_returns_coordinates_for_valid_address()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                [
                    'lat' => '52.5162746',
                    'lon' => '13.3777041',
                    'display_name' => 'Brandenburg Gate, Berlin, Germany',
                    'place_id' => 12345,
                ],
            ], 200),
        ]);

        $result = $this->service->geocode('Brandenburg Gate, Berlin');

        $this->assertNotNull($result);
        $this->assertEqualsWithDelta(52.5163, $result['lat'], 0.001);
        $this->assertEqualsWithDelta(13.3777, $result['lng'], 0.001);
        $this->assertEquals('Brandenburg Gate, Berlin, Germany', $result['display_name']);
        $this->assertEquals('12345', $result['place_id']);
    }

    #[Test]
    public function geocode_returns_null_for_no_results()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([], 200),
        ]);

        $result = $this->service->geocode('nonexistent address xyz');

        $this->assertNull($result);
    }

    #[Test]
    public function geocode_returns_null_on_api_failure()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response('Server Error', 500),
        ]);

        $result = $this->service->geocode('Berlin');

        $this->assertNull($result);
    }

    #[Test]
    public function geocode_sends_correct_parameters()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Test'],
            ], 200),
        ]);

        // Use a unique address to avoid cache hits from other tests
        $this->service->geocode('Berlin-unique-test-addr', ['countrycodes' => 'de']);

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), 'https://nominatim.example.com/search')
                && $request['q'] === 'Berlin-unique-test-addr'
                && $request['format'] === 'json'
                && $request['limit'] === 1
                && $request['addressdetails'] === 1
                && $request['countrycodes'] === 'de';
        });
    }

    #[Test]
    public function geocode_sends_user_agent_header()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Test'],
            ], 200),
        ]);

        $this->service->geocode('Berlin');

        Http::assertSent(function ($request) {
            return $request->hasHeader('User-Agent', 'TestAgent/1.0');
        });
    }

    #[Test]
    public function geocode_caches_results()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Berlin'],
            ], 200),
        ]);

        // First call — hits the API
        $result1 = $this->service->geocode('Berlin');
        $this->assertNotNull($result1);

        // Second call — should be cached (no additional HTTP request)
        $result2 = $this->service->geocode('Berlin');
        $this->assertEquals($result1, $result2);

        // Only one HTTP request should have been made
        Http::assertSentCount(1);
    }

    #[Test]
    public function geocache_key_is_case_insensitive()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Berlin'],
            ], 200),
        ]);

        $result1 = $this->service->geocode('Berlin, Germany');
        $result2 = $this->service->geocode('berlin, germany');

        $this->assertEquals($result1, $result2);
        Http::assertSentCount(1); // Only first call hit the API
    }

    #[Test]
    public function geocode_handles_whitespace_in_address()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Berlin'],
            ], 200),
        ]);

        $result1 = $this->service->geocode('  Berlin  ');
        $result2 = $this->service->geocode('Berlin');

        $this->assertEquals($result1, $result2);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_endpoint_and_user_agent_come_from_the_nominatim_config_entry()
    {
        config()->set('services.nominatim.base_url', 'https://geocoder.example.com');
        config()->set('services.nominatim.user_agent', 'Roundup/2.0 (ops@roundup.games)');
        Http::fake([
            'geocoder.example.com/search*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Berlin'],
            ], 200),
        ]);

        (new GeocodingService)->geocode('Berlin');

        Http::assertSent(fn ($request) => $request->hasHeader('User-Agent', 'Roundup/2.0 (ops@roundup.games)'));
    }

    #[Test]
    public function a_blank_env_value_falls_back_to_the_defaults_instead_of_overriding_them()
    {
        config()->set('services.nominatim.base_url', '');
        config()->set('services.nominatim.user_agent', '');
        config()->set('app.name', 'Roundup Games');
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                ['lat' => '52.5', 'lon' => '13.4', 'display_name' => 'Berlin'],
            ], 200),
        ]);

        (new GeocodingService)->geocode('Berlin');

        Http::assertSent(fn ($request) => $request->hasHeader('User-Agent', 'Roundup Games/'.app()->version()));
    }

    // ── Reverse City (zoom=10, two-decimal point) ─────

    #[Test]
    public function reverse_city_asks_for_the_city_at_a_two_decimal_point()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->berlinCity(), 200),
        ]);

        $this->service->reverseCity(52.5163, 13.3777);

        $this->assertSame([
            'lat' => '52.52',
            'lon' => '13.38',
            'zoom' => '10',
            'format' => 'jsonv2',
            'addressdetails' => '1',
            'extratags' => '1',
            'namedetails' => '1',
        ], $this->lastSentQuery());
    }

    #[Test]
    public function reverse_city_returns_the_normalised_city()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->berlinCity(), 200),
        ]);

        $result = $this->service->reverseCity(52.5163, 13.3777);

        $this->assertSame([
            'osm_type' => 'relation',
            'osm_id' => 62422,
            'osm_class' => 'boundary',
            'wikidata_id' => 'Q64',
            'name' => 'Berlin',
            'names' => [],
            'country_code' => 'DEU',
            'latitude' => 52.5173885,
            'longitude' => 13.3951309,
        ], $result);
    }

    #[Test]
    public function reverse_city_returns_null_for_anything_that_is_not_city_level()
    {
        // The live answers: the same Berlin point at zoom=13 is the borough
        // Mitte; a POI is never a city; an error body is not a result.
        $bodies = [$this->mitteBorough(), $this->cafePlace(), ['error' => 'Unable to geocode']];
        $calls = 0;

        Http::fake(function () use ($bodies, &$calls) {
            return Http::response($bodies[$calls++], 200);
        });

        $this->assertNull($this->service->reverseCity(52.5163, 13.3777));
        $this->assertNull($this->service->reverseCity(52.5288, 13.3994));
        $this->assertNull($this->service->reverseCity(48.1372, 11.5756));

        Http::assertSentCount(3);
    }

    #[Test]
    public function reverse_city_shares_one_lookup_across_a_rounded_cell()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->berlinCity(), 200),
        ]);

        $first = $this->service->reverseCity(52.5163, 13.3777);
        $second = $this->service->reverseCity(52.5199, 13.3844);

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
    }

    // ── Reverse District (zoom=13, three-decimal point) ──

    #[Test]
    public function reverse_district_asks_for_the_district_at_a_three_decimal_point()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->mitteBorough(), 200),
        ]);

        $this->service->reverseDistrict(52.51634, 13.37771);

        $this->assertSame([
            'lat' => '52.516',
            'lon' => '13.378',
            'zoom' => '13',
            'format' => 'jsonv2',
        ], $this->lastSentQuery());
    }

    #[Test]
    public function reverse_district_returns_the_name_of_a_district_only()
    {
        $calls = 0;

        Http::fake(function () use (&$calls) {
            return Http::response($calls++ === 0 ? $this->mitteBorough() : $this->berlinCity(), 200);
        });

        $this->assertSame('Mitte', $this->service->reverseDistrict(52.51634, 13.37771));
        $this->assertNull($this->service->reverseDistrict(52.52, 13.41));
    }

    #[Test]
    public function reverse_district_is_cached_per_rounded_point()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->mitteBorough(), 200),
        ]);

        $this->assertSame('Mitte', $this->service->reverseDistrict(52.51634, 13.37771));
        $this->assertSame('Mitte', $this->service->reverseDistrict(52.5161, 13.3779));

        Http::assertSentCount(1);
    }

    // ── Search ──────────────────────────────────────────

    #[Test]
    public function search_cities_sends_alpha_2_country_codes_with_a_limit_of_five()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->berlinCity()], 200),
        ]);

        $this->service->searchCities('Berlin', ['DEU', 'AUT', 'ZZZ']);

        $this->assertSame([
            'q' => 'Berlin',
            'limit' => '5',
            'format' => 'jsonv2',
            'addressdetails' => '1',
            'extratags' => '1',
            'namedetails' => '1',
            'countrycodes' => 'de,at',
        ], $this->lastSentQuery());
    }

    #[Test]
    public function search_cities_omits_the_country_filter_when_none_is_given()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->berlinCity()], 200),
        ]);

        $this->service->searchCities('Berlin');

        $this->assertArrayNotHasKey('countrycodes', $this->lastSentQuery());
    }

    #[Test]
    public function search_cities_keeps_only_city_level_results()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([
                $this->cafePlace(),
                $this->berlinCity(),
                $this->mitteBorough(),
                $this->potsdamCity(),
            ], 200),
        ]);

        $results = $this->service->searchCities('Berlin');

        $this->assertSame(['Berlin', 'Potsdam'], array_column($results, 'name'));
        $this->assertSame(self::CITY_SHAPE_KEYS, array_keys($results[0]));
        $this->assertSame('DEU', $results[0]['country_code']);
        $this->assertSame('Q1711', $results[1]['wikidata_id']);
    }

    #[Test]
    public function search_cities_returns_at_most_five_results()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response($this->manyCities(7), 200),
        ]);

        $this->assertCount(5, $this->service->searchCities('dorf'));
    }

    #[Test]
    public function search_cities_is_cached_by_normalised_query()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->berlinCity()], 200),
        ]);

        $first = $this->service->searchCities('Berlin, Germany', ['DEU']);
        $second = $this->service->searchCities('  berlin, germany ', ['DEU']);

        $this->assertSame($first, $second);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_narrower_country_filter_is_a_different_lookup()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->berlinCity()], 200),
        ]);

        $this->service->searchCities('Berlin');
        $this->service->searchCities('Berlin', ['DEU']);

        Http::assertSentCount(2);
    }

    #[Test]
    public function an_empty_query_is_not_a_lookup()
    {
        $this->service->searchCities('   ');
        $this->service->searchPlaces('   ');
        $this->service->searchNeighborhoods('   ', ['minLat' => 52.4, 'maxLat' => 52.6, 'minLng' => 13.3, 'maxLng' => 13.5]);

        Http::assertNothingSent();
    }

    #[Test]
    public function search_places_returns_every_kind_of_place_in_the_place_shape()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->cafePlace(), $this->berlinCity()], 200),
        ]);

        $results = $this->service->searchPlaces('Berlin');

        $this->assertCount(2, $results);
        $this->assertSame([
            'osm_type' => 'node',
            'osm_id' => 240109033,
            'osm_class' => 'amenity',
            'wikidata_id' => null,
            'name' => 'Café Berlin',
            'display_name' => 'Café Berlin, Torstraße, Mitte, Berlin, Deutschland',
            'latitude' => 52.5288,
            'longitude' => 13.3994,
            'address' => ['road' => 'Torstraße', 'city' => 'Berlin', 'country_code' => 'DEU'],
            'addresstype' => 'amenity',
            'country_code' => 'DEU',
            'place_id' => '258812410',
        ], $results[0]);
        $this->assertSame('city', $results[1]['addresstype']);
        // A result Nominatim sent without the legacy key carries null, never an empty string.
        $this->assertNull($results[1]['place_id']);
    }

    #[Test]
    public function a_result_without_a_name_is_no_place_candidate()
    {
        // An address-level object — a building, a house number — comes back from
        // Nominatim without a name (an address search such as "Hauptstraße 12,
        // Berlin" answers mostly with those). Its object is shared by every venue
        // at that address, so it is nobody's identity, and the intake refuses a
        // candidate with no name: offered, it would be a dead end.
        $building = array_replace($this->cafePlace(), [
            'name' => null,
            'addresstype' => 'building',
            'osm_type' => 'way',
            'osm_id' => 123456789,
        ]);

        Http::fake([
            'nominatim.example.com/search*' => Http::response([$building, $this->cafePlace()], 200),
        ]);

        $results = $this->service->searchPlaces('Hauptstraße 12, Berlin');

        $this->assertCount(1, $results);
        $this->assertSame('Café Berlin', $results[0]['name']);
    }

    #[Test]
    public function search_neighborhoods_restricts_the_search_to_the_bounding_box()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->cafePlace()], 200),
        ]);

        $results = $this->service->searchNeighborhoods('Café', [
            'minLat' => 52.4,
            'maxLat' => 52.6,
            'minLng' => 13.3,
            'maxLng' => 13.5,
        ]);

        $this->assertSame([
            'q' => 'Café',
            'limit' => '5',
            'format' => 'jsonv2',
            'addressdetails' => '1',
            'extratags' => '1',
            'namedetails' => '1',
            'viewbox' => '13.300000,52.400000,13.500000,52.600000',
            'bounded' => '1',
        ], $this->lastSentQuery());
        $this->assertSame(['Café Berlin'], array_column($results, 'name'));
    }

    // ── App-wide limiter (one request per second) ──────

    #[Test]
    public function a_second_lookup_waits_for_the_next_second_before_it_leaves()
    {
        $departures = [];

        Http::fake(function () use (&$departures) {
            $departures[] = now()->getPreciseTimestamp(3);

            return Http::response([$this->berlinCity()], 200);
        });

        $this->service->searchCities('Berlin');
        $this->service->searchCities('Potsdam');

        Http::assertSentCount(2);
        $this->assertCount(2, $departures);
        $this->assertGreaterThanOrEqual(1000, $departures[1] - $departures[0]);
    }

    #[Test]
    public function a_lookup_is_dropped_after_three_seconds_without_a_slot_and_logs_it()
    {
        $this->captureLogRecords();
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->berlinCity(), 200),
        ]);

        // The faked sleep advances Carbon from wherever the clock stands: freeze it first.
        $this->freezeTime();

        // Someone else holds the budget for a while.
        RateLimiter::hit('nominatim:global', 60);
        $startedAt = now()->getPreciseTimestamp(3);

        $result = $this->service->reverseCity(52.5163, 13.3777);

        $this->assertNull($result);
        $this->assertEqualsWithDelta(3000, now()->getPreciseTimestamp(3) - $startedAt, 0.001);
        Http::assertNothingSent();
        $this->assertSame([
            'message' => 'geocoding.throttled',
            'level_name' => 'WARNING',
            'context' => ['operation' => 'reverse_city', 'waited_seconds' => 3],
        ], $this->logRecord('geocoding.throttled'));

        // A dropped lookup is not an answer: nothing was cached as a miss.
        RateLimiter::clear('nominatim:global');

        $this->assertNotNull($this->service->reverseCity(52.5163, 13.3777));
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_cached_lookup_is_served_while_the_budget_is_spent()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->berlinCity(), 200),
        ]);

        $first = $this->service->reverseCity(52.5163, 13.3777);

        $this->freezeTime();
        RateLimiter::hit('nominatim:global', 60);
        $startedAt = now()->getPreciseTimestamp(3);

        $this->assertSame($first, $this->service->reverseCity(52.5163, 13.3777));
        $this->assertEqualsWithDelta(0, now()->getPreciseTimestamp(3) - $startedAt, 0.001);
        Http::assertSentCount(1);
    }

    // ── Logging ─────────────────────────────────────────

    #[Test]
    public function no_log_line_carries_a_query_an_address_or_a_coordinate()
    {
        $this->captureLogRecords();

        // One callback, toggled by state: every third call times out, every
        // third-but-one fails with a 500, the rest come back empty.
        $calls = 0;

        Http::fake(function () use (&$calls) {
            $calls++;

            return match ($calls % 3) {
                1 => throw new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds for https://nominatim.example.com/search?q=Brandenburg+Gate%2C+Berlin'),
                2 => Http::response('Server Error', 500),
                default => Http::response([], 200),
            };
        });

        $this->service->geocode('Brandenburg Gate, Berlin');
        $this->service->reverseCity(52.5163, 13.3777);
        $this->service->reverseDistrict(52.5163, 13.3777);
        $this->service->searchCities('Brandenburg Gate, Berlin');
        $this->service->searchPlaces('Brandenburg Gate, Berlin');
        // Sixth call: the empty branch, so geocoding.no_result stays covered.
        $this->service->geocode('Potsdam');
        $this->service->searchNeighborhoods('Mitte', ['minLat' => 52.4, 'maxLat' => 52.6, 'minLng' => 13.3, 'maxLng' => 13.5]);
        $this->service->searchPlaces('Mitte');

        $records = $this->logRecords();

        $this->assertNotEmpty($records);
        $this->assertNotNull($this->logRecord('geocoding.lookup_failed'));
        $this->assertNotNull($this->logRecord('geocoding.no_result'));

        $dumped = (string) json_encode($records);

        foreach (['Brandenburg', 'Potsdam', 'Gate', '52.5163', '13.3777', '52.52', '13.38', '52.516', 'q=', 'nominatim.example.com'] as $needle) {
            $this->assertStringNotContainsString($needle, $dumped);
        }

        foreach ($records as $record) {
            $this->assertContains($record['message'], ['geocoding.lookup_failed', 'geocoding.no_result']);
            $this->assertSame([], array_values(array_diff(array_keys($record['context']), self::LOG_CONTEXT_KEYS)));
        }
    }

    // ── Connection Error Handling ──────────────────────

    #[Test]
    public function geocode_handles_connection_timeout()
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $result = $this->service->geocode('Berlin');

        $this->assertNull($result);
    }

    #[Test]
    public function a_failed_connection_is_logged_without_the_url_it_was_trying_to_reach()
    {
        $this->captureLogRecords();

        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host for https://nominatim.example.com/search?q=Alexanderplatz'));

        $this->assertSame([], $this->service->searchPlaces('Alexanderplatz'));

        $this->assertSame([
            'message' => 'geocoding.lookup_failed',
            'level_name' => 'WARNING',
            'context' => ['operation' => 'search_places', 'reason' => 'connection', 'curl_error' => 6],
        ], $this->logRecord('geocoding.lookup_failed'));
    }

    // ── Fixtures: the live answers recorded in the research dossier ──

    // ── Names per language (D390) ────────────────────

    #[Test]
    public function a_city_comes_back_with_its_names_per_supported_language()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->munichCity(), 200),
        ]);

        $city = $this->service->reverseCity(48.1351, 11.5820);

        $this->assertSame('München', $city['name']);
        // Only the application's languages are kept; "name:it" is dropped.
        $this->assertSame(['en' => 'Munich', 'de' => 'München'], $city['names']);
    }

    #[Test]
    public function a_language_without_a_name_of_its_own_takes_the_local_name()
    {
        Http::fake([
            'nominatim.example.com/search*' => Http::response([$this->namedCity('Marl', 63460, 'de', [
                'name' => 'Marl',
                'name:de' => 'Marl',
            ], 'town')], 200),
        ]);

        $cities = $this->service->searchCities('Marl');

        $this->assertSame(['en' => 'Marl', 'de' => 'Marl'], $cities[0]['names']);
    }

    #[Test]
    public function a_result_without_names_answers_with_none()
    {
        Http::fake([
            'nominatim.example.com/reverse*' => Http::response($this->berlinCity(), 200),
        ]);

        // berlinCity() carries no namedetails: nothing is invented.
        $this->assertSame([], $this->service->reverseCity(52.5163, 13.3777)['names']);
    }

    #[Test]
    public function lookup_cities_asks_for_every_identity_in_one_request()
    {
        Http::fake([
            'nominatim.example.com/lookup*' => Http::response([$this->viennaCity(), $this->munichCity()], 200),
        ]);

        $cities = $this->service->lookupCities([
            ['osm_type' => 'relation', 'osm_id' => 62428],
            ['osm_type' => 'R', 'osm_id' => 109166],
            ['osm_type' => 'relation', 'osm_id' => 62428],
            ['osm_type' => 'node', 'osm_id' => 0],
            ['osm_type' => '', 'osm_id' => 99],
        ]);

        Http::assertSentCount(1);
        $this->assertSame('R62428,R109166', $this->lastSentQuery()['osm_ids']);
        $this->assertSame('1', $this->lastSentQuery()['namedetails']);
        // /lookup answers in no particular order: match by the OSM triple.
        $this->assertSame(['Wien', 'München'], array_column($cities, 'name'));
        $this->assertSame('Vienna', $cities[0]['names']['en']);
        $this->assertSame('Wien', $cities[0]['names']['de']);
        $this->assertSame('Munich', $cities[1]['names']['en']);
    }

    #[Test]
    public function lookup_cities_answers_nothing_when_the_request_fails()
    {
        Http::fake([
            'nominatim.example.com/lookup*' => Http::response('upstream error', 500),
        ]);

        $this->assertSame([], $this->service->lookupCities([['osm_type' => 'relation', 'osm_id' => 62428]]));

        Http::assertSentCount(1);
    }

    #[Test]
    public function lookup_cities_splits_more_than_fifty_identities()
    {
        Http::fake([
            'nominatim.example.com/lookup*' => Http::response([], 200),
        ]);

        $identities = [];

        for ($id = 1; $id <= 51; $id++) {
            $identities[] = ['osm_type' => 'relation', 'osm_id' => $id];
        }

        $this->service->lookupCities($identities);

        Http::assertSentCount(2);
    }

    /**
     * Berlin at zoom=10: relation 62422, addresstype city, Wikidata Q64.
     *
     * @return array<string, mixed>
     */
    private function berlinCity(): array
    {
        return [
            'osm_type' => 'relation',
            'osm_id' => 62422,
            'lat' => '52.5173885',
            'lon' => '13.3951309',
            'name' => 'Berlin',
            'display_name' => 'Berlin, Deutschland',
            'address' => [
                'city' => 'Berlin',
                'state' => 'Berlin',
                'ISO3166-2-lvl4' => 'DE-BE',
                'country' => 'Deutschland',
                'country_code' => 'de',
            ],
            'addresstype' => 'city',
            'category' => 'boundary',
            'type' => 'administrative',
            'extratags' => [
                'wikidata' => 'Q64',
                'population' => '3644826',
            ],
        ];
    }

    /**
     * The same Berlin point at zoom=13: the borough Mitte, relation 16347.
     *
     * @return array<string, mixed>
     */
    private function mitteBorough(): array
    {
        return [
            'osm_type' => 'relation',
            'osm_id' => 16347,
            'lat' => '52.5367417',
            'lon' => '13.4070875',
            'name' => 'Mitte',
            'display_name' => 'Mitte, Berlin, Deutschland',
            'address' => [
                'borough' => 'Mitte',
                'city' => 'Berlin',
                'state' => 'Berlin',
                'country_code' => 'de',
            ],
            'addresstype' => 'borough',
            'category' => 'boundary',
            'type' => 'administrative',
            'extratags' => [
                'wikidata' => 'Q163966',
            ],
        ];
    }

    /**
     * Potsdam at zoom=10: relation 62369, addresstype city, Wikidata Q1711.
     *
     * @return array<string, mixed>
     */
    private function potsdamCity(): array
    {
        return [
            'osm_type' => 'relation',
            'osm_id' => 62369,
            'lat' => '52.4009309',
            'lon' => '13.0591397',
            'name' => 'Potsdam',
            'display_name' => 'Potsdam, Brandenburg, Deutschland',
            'address' => [
                'city' => 'Potsdam',
                'state' => 'Brandenburg',
                'country_code' => 'de',
            ],
            'addresstype' => 'city',
            'category' => 'boundary',
            'type' => 'administrative',
            'extratags' => [
                'wikidata' => 'Q1711',
            ],
        ];
    }

    /**
     * A point of interest: never a city, and carrying no Wikidata id.
     *
     * @return array<string, mixed>
     */
    private function cafePlace(): array
    {
        return [
            'osm_type' => 'node',
            'osm_id' => 240109033,
            'lat' => '52.5288',
            'lon' => '13.3994',
            'name' => 'Café Berlin',
            'display_name' => 'Café Berlin, Torstraße, Mitte, Berlin, Deutschland',
            'address' => [
                'road' => 'Torstraße',
                'city' => 'Berlin',
                'country_code' => 'de',
            ],
            'addresstype' => 'amenity',
            'category' => 'amenity',
            'type' => 'cafe',
            'place_id' => 258812410,
            'extratags' => [
                'cuisine' => 'german',
            ],
        ];
    }

    /**
     * Berlin followed by synthetic city relations, for the five-result cap.
     *
     * @return list<array<string, mixed>>
     */
    private function manyCities(int $count): array
    {
        $cities = [$this->berlinCity()];

        for ($i = 1; $i < $count; $i++) {
            $cities[] = [
                'osm_type' => 'relation',
                'osm_id' => 1000 + $i,
                'lat' => (string) (50 + $i),
                'lon' => '10.0',
                'name' => 'Dorf '.$i,
                'display_name' => 'Dorf '.$i.', Deutschland',
                'address' => ['city' => 'Dorf '.$i, 'country_code' => 'de'],
                'addresstype' => 'city',
                'category' => 'boundary',
                'type' => 'administrative',
            ];
        }

        return $cities;
    }

    /**
     * The query string of the last request that left, as it was sent.
     *
     * @return array<string, string>
     */
    private function lastSentQuery(): array
    {
        $recorded = Http::recorded();
        $last = $recorded[count($recorded) - 1][0];

        parse_str((string) parse_url($last->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * Munich at zoom=10: relation 62428, with what OpenStreetMap calls it in
     * three languages (the third is not one the application speaks).
     *
     * @return array<string, mixed>
     */
    private function munichCity(): array
    {
        return $this->namedCity('München', 62428, 'de', [
            'name' => 'München',
            'name:de' => 'München',
            'name:en' => 'Munich',
            'name:it' => 'Monaco di Baviera',
        ]);
    }

    /**
     * Vienna at zoom=10: relation 109166, named Wien in German.
     *
     * @return array<string, mixed>
     */
    private function viennaCity(): array
    {
        return $this->namedCity('Wien', 109166, 'at', [
            'name' => 'Wien',
            'name:de' => 'Wien',
            'name:en' => 'Vienna',
        ]);
    }

    /**
     * A city-level body with names per language, as /reverse, /search and
     * /lookup answer them since namedetails is requested (D390).
     *
     * @param  array<string, string>  $namedetails
     * @return array<string, mixed>
     */
    private function namedCity(string $name, int $osmId, string $countryCode, array $namedetails, string $addressType = 'city'): array
    {
        return [
            'osm_type' => 'relation',
            'osm_id' => $osmId,
            'lat' => '48.1351',
            'lon' => '11.5820',
            'name' => $name,
            'display_name' => $name.', Land',
            'address' => [
                'city' => $name,
                'country_code' => $countryCode,
            ],
            'addresstype' => $addressType,
            'category' => 'boundary',
            'type' => 'administrative',
            'extratags' => [
                'wikidata' => 'Q1726',
            ],
            'namedetails' => $namedetails,
        ];
    }
}
