<?php

namespace App\Console\Dev;

use App\Dto\CharterContent;
use App\Enums\ActivityType;
use App\Enums\AttendanceStatus;
use App\Enums\CampaignStatus;
use App\Enums\ExperienceLevel;
use App\Enums\GameStatus;
use App\Enums\GameType;
use App\Enums\GmProficiency;
use App\Enums\LocalSubscriptionSource;
use App\Enums\OAuthProvider;
use App\Enums\ParticipantRole;
use App\Enums\ParticipantStatus;
use App\Enums\RelationshipType;
use App\Enums\VenueType;
use App\Enums\VibeFlag;
use App\Enums\Visibility;
use App\Models\Campaign;
use App\Models\City;
use App\Models\EventAnnouncement;
use App\Models\EventRegistration;
use App\Models\Game;
use App\Models\GameBulletin;
use App\Models\GameSystem;
use App\Models\Location;
use App\Models\MembershipType;
use App\Models\Review;
use App\Models\SessionZeroSurvey;
use App\Models\User;
use App\Notifications\ApplicationApproved;
use App\Notifications\BaseNotification;
use App\Notifications\BulletinPosted;
use App\Notifications\CharterPublished;
use App\Notifications\DebriefingAvailable;
use App\Notifications\EntityCancelled;
use App\Notifications\EntityInvitation;
use App\Notifications\EventAnnouncementPublished;
use App\Notifications\EventRegistrationConfirmed;
use App\Notifications\NewApplication;
use App\Notifications\NewFollower;
use App\Notifications\ParticipantJoined;
use App\Notifications\PlayerBenched;
use App\Notifications\PromotedFromBench;
use App\Notifications\RecapPosted;
use App\Notifications\ReviewReported;
use App\Notifications\SessionAddedToCampaign;
use App\Notifications\SessionReminder;
use App\Notifications\WaitlistPromoted;
use App\Services\CityAliasService;
use App\Services\CityDirectoryService;
use App\Services\Geohash;
use Carbon\Carbon;
use Database\Factories\UserFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Paddle\Subscription as CashierSubscription;
use Laravel\Paddle\Transaction as CashierTransaction;
use Spatie\Permission\Models\Role;

class DemoSeedCommand extends Command
{
    protected $signature = 'demo:seed
        {--users=10000 : Total users to create}
        {--gms=500 : Number of game organizers}
        {--subscribers=100 : GMs with paid membership}
        {--cohort-only : Skip the noise blocks; seed only what the badge-cohort contract needs (fast path for DemoCohortProofTest)}
        {--dry-run : Simulate without writing to the database}';

    protected $description = 'Seed a realistic 10k-user dataset with games, campaigns, reviews, and social graph.';

    public const MARKER = '[TEST]';

    private const PASSWORD = 'Demo1234!';

    /**
     * The demo hubs: each demo city's canonical identity as OpenStreetMap
     * holds it (its relation and Wikidata id) and its centroid. Every demo
     * venue is linked to its city's hub and every demo member's home area is
     * that hub, optionally refined to a neighborhood (D351); the seeder
     * finds the registry row or creates it.
     *
     * Real identities on purpose (D359): a hub with a made-up OSM id reads as
     * canonical to cityhubs:rebuild-canonical, which then never adopts the
     * real object — and the next real lookup files that object beside it
     * under a suffixed slug, the split registry the rebuild exists to remove.
     * (Relation ids as Nominatim returned them on 2026-12-04.)
     *
     * `names` is what OpenStreetMap calls the city in each language (D390),
     * pinned for the one hub whose names differ; a hub without it is shown
     * under its registry name everywhere.
     *
     * @var array<string, array{lat: float, lng: float, osm_id: int, wikidata_id: string, names?: array<string, string>}>
     */
    private const HOME_HUBS = [
        'Berlin' => ['lat' => 52.5173885, 'lng' => 13.3951309, 'osm_id' => 62422, 'wikidata_id' => 'Q64'],
        'Hamburg' => ['lat' => 53.5501721, 'lng' => 10.0013165, 'osm_id' => 62782, 'wikidata_id' => 'Q1055'],
        'München' => ['lat' => 48.1371079, 'lng' => 11.5753822, 'osm_id' => 62428, 'wikidata_id' => 'Q1726', 'names' => ['en' => 'Munich', 'de' => 'München']],
    ];

    /**
     * What the seeder writes on each demo hub when it curates it: the
     * introduction a visitor reads under the hub's title, per language, and
     * whether the hub is featured (Berlin: it then shows in the featured
     * rail). The texts describe the scene and the page, never counts —
     * counts on a hub page are live.
     *
     * @var array<string, array{featured: bool, intro: array<string, string>}>
     */
    private const HUB_CURATION = [
        'Berlin' => [
            'featured' => true,
            'intro' => [
                'en' => 'Berlin\'s tabletop scene runs from café tables in Kreuzberg and Neukölln to club nights in Wedding and convention weekends in Moabit. This page gathers the public games, campaigns and events in and around the city, and the venues where you can sit down and play.',
                'de' => 'Berlins Tabletop-Szene reicht vom Cafétisch in Kreuzberg und Neukölln über Spieleabende in Wedding bis zum Convention-Wochenende in Moabit. Diese Seite bündelt die öffentlichen Runden, Kampagnen und Events in und um die Stadt — und die Veranstaltungsorte, an denen Du Dich zum Spielen niederlassen kannst.',
            ],
        ],
        'Hamburg' => [
            'featured' => false,
            'intro' => [
                'en' => 'In Hamburg the games night is never far: café tables in St. Pauli and Eimsbüttel, a back room in Altona, and open-air rounds in Planten un Blomen in summer. Find public games, campaigns and events across the city, and the venues that host them.',
                'de' => 'In Hamburg ist der Spieleabend nie weit: Cafétische in St. Pauli und Eimsbüttel, ein Hinterzimmer in Altona und im Sommer Runden im Freien in Planten un Blomen. Finde öffentliche Runden, Kampagnen und Events in der ganzen Stadt — und die Veranstaltungsorte, die dafür Raum geben.',
            ],
        ],
        'München' => [
            'featured' => false,
            'intro' => [
                'en' => 'Munich\'s tabletop scene is at home in Schwabing\'s game cafés, the bars around Glockenbach and Haidhausen, and on the lawns of the Englischer Garten in summer. See which public games, campaigns and events are coming up in and around the city, and where you can join a table.',
                'de' => 'Münchens Tabletop-Szene ist zu Hause in den Spielecafés Schwabings, den Bars rund ums Glockenbachviertel und Haidhausen — und im Sommer auf den Wiesen des Englischen Gartens. Sieh nach, welche öffentlichen Runden, Kampagnen und Events in und um die Stadt anstehen, und wo Du zu einem Tisch kommst.',
            ],
        ],
    ];

    /**
     * Real districts of each demo city with the approximate centre of each —
     * what Nominatim returns for a member's device cell. A geohash-5 cell
     * is about 4.9 km × 3 km, and the platform records one district per
     * cell, so where two districts share a cell only the first is handed out
     * (cityDistricts()).
     *
     * @var array<string, list<array{string, float, float}>>
     */
    private const DISTRICTS = [
        'Berlin' => [
            ['Kreuzberg', 52.4985, 13.4035],
            ['Prenzlauer Berg', 52.5340, 13.4240],
            ['Friedrichshain', 52.5160, 13.4530],
            ['Wedding', 52.5460, 13.3510],
            ['Charlottenburg', 52.5050, 13.2880],
            ['Schöneberg', 52.4840, 13.3480],
            ['Steglitz', 52.4570, 13.3190],
            ['Spandau', 52.5360, 13.1990],
            ['Pankow', 52.5680, 13.4110],
        ],
        'Hamburg' => [
            ['St. Pauli', 53.5525, 9.9620],
            ['Eimsbüttel', 53.5670, 9.9610],
            ['Winterhude', 53.5860, 10.0150],
            ['Barmbek', 53.5810, 10.0440],
            ['Wandsbek', 53.5675, 10.0700],
            ['Harburg', 53.4595, 9.9770],
            ['Altona', 53.5520, 9.9380],
            ['Ottensen', 53.5455, 9.9250],
            ['Niendorf', 53.6000, 9.9500],
            ['Wilhelmsburg', 53.5070, 10.0100],
        ],
        'München' => [
            ['Schwabing', 48.1630, 11.5860],
            ['Glockenbach', 48.1280, 11.5670],
            ['Sendling', 48.1180, 11.5490],
            ['Neuhausen', 48.1520, 11.5440],
            ['Bogenhausen', 48.1430, 11.6130],
            ['Pasing', 48.1410, 11.4580],
            ['Laim', 48.1370, 11.5030],
            ['Giesing', 48.1180, 11.5900],
            ['Milbertshofen', 48.1810, 11.5780],
            ['Haidhausen', 48.1320, 11.5940],
        ],
    ];

    /**
     * The demo venues. Every entry is a complete place: its type, where it
     * is, what it is like, and — for the venues the seeder invents — how a
     * game fits there (fee, house rules, what to tell players about the
     * space). A handful are real public places (libraries and parks) and
     * carry only what is generally known about them; no fees, rules or
     * websites are invented for a real business.
     *
     * All are verified, so each commercial venue gets a public page and is
     * listed on /venues and on its hub. Parks are typed `other` on purpose:
     * a place for games, without a venue page. `managed` hands the venue to
     * a demo organizer of its city once the organizers exist.
     *
     * Names are unique: the drift sweep flags the same name twice within
     * 200 m as a duplicate.
     *
     * @var array<string, list<array{name: string, type: string, address: string, plz: string, lat: float, lng: float, desc: string, website?: string, meta?: array{fee?: string, rules?: string, overlap?: string}, managed?: bool}>>
     */
    private const VENUES = [
        'Berlin' => [
            // Real places.
            ['name' => 'Café Oblomow', 'type' => 'cafe', 'address' => 'Knaackstr. 22', 'plz' => '10405', 'lat' => 52.5375, 'lng' => 13.4235,
                'desc' => 'Café in Prenzlauer Berg with shelves of board games. Order at the counter and settle into one of the cosy back-room tables for an afternoon.'],
            ['name' => 'Zentral- und Landesbibliothek Berlin', 'type' => 'library', 'address' => 'Blücherplatz 1', 'plz' => '10961', 'lat' => 52.5030, 'lng' => 13.3960,
                'desc' => 'Berlin\'s central library in Kreuzberg. Free entry, reading rooms and plenty of tables for a quiet afternoon game.',
                'website' => 'https://zlb.de'],
            ['name' => 'Tempelhofer Feld', 'type' => 'other', 'address' => 'Columbia-Damm', 'plz' => '12101', 'lat' => 52.4780, 'lng' => 13.4000,
                'desc' => 'Former airfield turned public park. In summer its wide plains are used for open-air games; bring a blanket and something to weigh down the cards.'],
            ['name' => 'Volkspark Friedrichshain', 'type' => 'other', 'address' => 'Am Friedrichshain 1', 'plz' => '10249', 'lat' => 52.5155, 'lng' => 13.4540,
                'desc' => 'Berlin\'s oldest city park, with a beer garden and meadows that work for picnic-style games in summer.'],
            ['name' => 'Das Gift', 'type' => 'bar', 'address' => 'Herrfurthstr. 13', 'plz' => '12049', 'lat' => 52.4840, 'lng' => 13.4340,
                'desc' => 'Small neighbourhood bar in Neukölln, a few minutes from Volkspark Hasenheide.'],
            // Invented places, complete with how a game fits there.
            ['name' => 'Spielwiese', 'type' => 'cafe', 'address' => 'Bergmannstr. 24', 'plz' => '10961', 'lat' => 52.4920, 'lng' => 13.3890,
                'desc' => 'Board-game café on Bergmannstraße in Kreuzberg. Games are chosen at the counter and brought to the table.',
                'meta' => ['fee' => '€3 table fee per person, taken off the bill', 'rules' => 'Games stay in the café — please return boxes to the shelf.']],
            ['name' => 'Next Level', 'type' => 'bar', 'address' => 'Oranienstr. 58', 'plz' => '10969', 'lat' => 52.4995, 'lng' => 13.4240,
                'desc' => 'Games bar in Kreuzberg: arcade cabinets and consoles along the walls, tables for board games in the middle.'],
            ['name' => 'Mitte Board Game Café', 'type' => 'cafe', 'address' => 'Auguststr. 20', 'plz' => '10117', 'lat' => 52.5275, 'lng' => 13.4010,
                'desc' => 'Board-game café in Mitte\'s gallery district. Two floors, a long games shelf and a kitchen that serves until late.',
                'meta' => ['fee' => '€3.50 table fee per person, taken off the bill', 'rules' => 'Please keep to one table per group; the mezzanine opens after 18:00.',
                    'overlap' => 'Weekend afternoons are busy — the quietest tables are upstairs before 15:00.'],
                'managed' => true],
            ['name' => 'Kneipe zum Würfel', 'type' => 'bar', 'address' => 'Sonnenallee 45', 'plz' => '12047', 'lat' => 52.4845, 'lng' => 13.4270,
                'desc' => 'Traditional Neukölln pub with a corner kept for games nights: wooden tables, cheap beer and little else.'],
            ['name' => 'Tabletop Treff', 'type' => 'community_center', 'address' => 'Gerichtstr. 23', 'plz' => '13347', 'lat' => 52.5460, 'lng' => 13.3520,
                'desc' => 'Member-run games club in Wedding with an open club night every Tuesday. Beginners get their own table.'],
            ['name' => 'Freiraum', 'type' => 'community_center', 'address' => 'Boxhagener Str. 18', 'plz' => '10245', 'lat' => 52.5145, 'lng' => 13.4555,
                'desc' => 'Community space in Friedrichshain with an open games night every Thursday and a shelf of donated games.',
                'meta' => ['fee' => 'Free — donations for the space are welcome', 'rules' => 'Bring your own games or pick one from the shelf.'],
                'managed' => true],
            ['name' => 'Zoulou Café', 'type' => 'cafe', 'address' => 'Gipsstr. 5', 'plz' => '10119', 'lat' => 52.5280, 'lng' => 13.4030,
                'desc' => 'Small café near Rosenthaler Platz: board games in the back room, cakes at the counter.'],
            ['name' => 'Spielkreis', 'type' => 'flgs', 'address' => 'Kantstr. 28', 'plz' => '10623', 'lat' => 52.5065, 'lng' => 13.3405,
                'desc' => 'Game store near Savignyplatz with two play tables and a weekly demo night for new releases.'],
            ['name' => 'Werkstatt-Halle Moabit', 'type' => 'convention', 'address' => 'Stromstr. 30', 'plz' => '10551', 'lat' => 52.5260, 'lng' => 13.3450,
                'desc' => 'Converted industrial hall in Moabit for conventions and larger games days: 400 square metres, a stage, a bar and a loading door.',
                'meta' => ['fee' => 'Rentable by the day for conventions and games days',
                    'overlap' => 'The loading door is open until 12:00 on event days; after that use the side entrance.'],
                'managed' => true],
            ['name' => 'Spieleabend Schöneberg', 'type' => 'community_center', 'address' => 'Goltzstr. 34', 'plz' => '10781', 'lat' => 52.4845, 'lng' => 13.3480,
                'desc' => 'Games night in a neighbourhood community hall in Schöneberg, on the first Saturday of the month.'],
            ['name' => 'Wühlischspiele', 'type' => 'cafe', 'address' => 'Wühlischstr. 12', 'plz' => '10245', 'lat' => 52.5130, 'lng' => 13.4525,
                'desc' => 'Games café and bar on Wühlischstraße: heavy Euros on weekdays, party games at the weekend.'],
            ['name' => 'Pankow Spielzimmer', 'type' => 'cafe', 'address' => 'Breite Str. 40', 'plz' => '13187', 'lat' => 52.5680, 'lng' => 13.4110,
                'desc' => 'Family-run games room in Pankow: a relaxed spot for afternoon games, children welcome.'],
            ['name' => 'Treptower Spieletreff', 'type' => 'bar', 'address' => 'Puschkinallee 12', 'plz' => '12435', 'lat' => 52.4885, 'lng' => 13.4615,
                'desc' => 'Canalside pub in Treptow; the back room hosts a fortnightly strategy games night.'],
            ['name' => 'Spandau Brettspielrunde', 'type' => 'community_center', 'address' => 'Carl-Schurz-Str. 20', 'plz' => '13597', 'lat' => 52.5370, 'lng' => 13.1975,
                'desc' => 'Weekly board game round in Spandau\'s old town, hosted in a community centre.'],
            ['name' => 'Steglitz Spielewelt', 'type' => 'flgs', 'address' => 'Schloßstr. 12', 'plz' => '12163', 'lat' => 52.4560, 'lng' => 13.3190,
                'desc' => 'Game store on Schloßstraße with tables for open play and a used-games exchange.'],
            ['name' => 'Würfelnest', 'type' => 'flgs', 'address' => 'Alt-Moabit 60', 'plz' => '10555', 'lat' => 52.5245, 'lng' => 13.3430,
                'desc' => 'Small game store in Moabit with a focus on family and two-player games; a table in the window for testing.',
                'managed' => true],
            ['name' => 'Lichtenberg Boardgame Meet', 'type' => 'community_center', 'address' => 'Möllendorffstr. 30', 'plz' => '10367', 'lat' => 52.5310, 'lng' => 13.4990,
                'desc' => 'Open games afternoon in Lichtenberg every Sunday, from children\'s games to heavy strategy.'],
            ['name' => 'Würfel & Wort', 'type' => 'flgs', 'address' => 'Boxhagener Str. 55', 'plz' => '10245', 'lat' => 52.5110, 'lng' => 13.4535,
                'desc' => 'Independent game store for role-playing games and indie titles; weekly one-shot nights in the basement.',
                'managed' => true],
            ['name' => 'Kneipe Kollwitzplatz', 'type' => 'bar', 'address' => 'Kollwitzstr. 45', 'plz' => '10405', 'lat' => 52.5335, 'lng' => 13.4215,
                'desc' => 'Corner pub off Kollwitzplatz: dice trays behind the bar and a back room for tables of six.'],
            ['name' => 'Tempelhof Spieltisch', 'type' => 'community_center', 'address' => 'Boyenstr. 15', 'plz' => '12101', 'lat' => 52.4700, 'lng' => 13.3950,
                'desc' => 'Weekly drop-in games evening in Tempelhof; beginners get a table of their own.'],
        ],
        'Hamburg' => [
            // Real places.
            ['name' => 'Bücherhallen Hamburg – Zentralbibliothek', 'type' => 'library', 'address' => 'Willy-Brandt-Str. 41', 'plz' => '20457', 'lat' => 53.5525, 'lng' => 9.9935,
                'desc' => 'Hamburg\'s central library just off the Mönckebergstraße: reading terraces, quiet rooms and a café.',
                'website' => 'https://www.buecherhallen.de'],
            ['name' => 'Planten un Blomen', 'type' => 'other', 'address' => 'Glacischaussee', 'plz' => '20355', 'lat' => 53.5595, 'lng' => 9.9700,
                'desc' => 'Large inner-city park between the Alster and the exhibition halls; lawns and benches for open-air games in summer.'],
            // Invented places, complete with how a game fits there.
            ['name' => 'Spielcafé St. Pauli', 'type' => 'cafe', 'address' => 'Reeperbahn 20', 'plz' => '20359', 'lat' => 53.5495, 'lng' => 9.9635,
                'desc' => 'Board-game café a few steps off the Reeperbahn, quieter than its address suggests.',
                'meta' => ['fee' => '€3 table fee per person', 'rules' => 'Under-18s are welcome until 20:00.'],
                'managed' => true],
            ['name' => 'Brettspielbar Sternschanze', 'type' => 'bar', 'address' => 'Sternstr. 12', 'plz' => '20357', 'lat' => 53.5595, 'lng' => 9.9690,
                'desc' => 'Games bar in Sternschanze: long wooden tables, a wall of games and a kitchen until midnight.'],
            ['name' => 'Tabletop Treff Eimsbüttel', 'type' => 'community_center', 'address' => 'Osterstr. 30', 'plz' => '20259', 'lat' => 53.5680, 'lng' => 9.9610,
                'desc' => 'Games club in Eimsbüttel meeting in a community centre; open night on Wednesdays.'],
            ['name' => 'Spieleabend Winterhude', 'type' => 'community_center', 'address' => 'Mühlenkamp 15', 'plz' => '22303', 'lat' => 53.5855, 'lng' => 10.0150,
                'desc' => 'Neighbourhood games night in Winterhude, every other Friday; all experience levels.'],
            ['name' => 'Board Game Night Altona', 'type' => 'bar', 'address' => 'Ottenser Hauptstr. 10', 'plz' => '22769', 'lat' => 53.5535, 'lng' => 9.9355,
                'desc' => 'Pub on Ottenser Hauptstraße with a back room for games; the weekly night fills up early.'],
            ['name' => 'Hamburg Spieletreff', 'type' => 'cafe', 'address' => 'Eppendorfer Baum 8', 'plz' => '20249', 'lat' => 53.5915, 'lng' => 9.9860,
                'desc' => 'Café near Eppendorfer Baum with a games shelf and a quiet room for longer rounds.'],
            ['name' => 'Kneipe zum Doppelkopf', 'type' => 'bar', 'address' => 'Süderstr. 25', 'plz' => '20097', 'lat' => 53.5420, 'lng' => 10.0225,
                'desc' => 'Card-game pub south of the Elbe bridges; a corner table is kept free for board games.'],
            ['name' => 'Wandsbek Spielewelt', 'type' => 'flgs', 'address' => 'Wandsbeker Allee 18', 'plz' => '22041', 'lat' => 53.5695, 'lng' => 10.0700,
                'desc' => 'Game store on Wandsbeker Allee with a big play area and weekend tournaments.'],
            ['name' => 'Harburg Brettspielabend', 'type' => 'community_center', 'address' => 'Lüneburger Str. 5', 'plz' => '21073', 'lat' => 53.4595, 'lng' => 9.9770,
                'desc' => 'Weekly board game evening in Harburg\'s centre, hosted in a community centre.'],
            ['name' => 'Barmbek Game Table', 'type' => 'cafe', 'address' => 'Fuhlsbüttler Str. 50', 'plz' => '22305', 'lat' => 53.5810, 'lng' => 10.0440,
                'desc' => 'Café on Fuhlsbüttler Straße with one long table kept for drop-in games.'],
            ['name' => 'Hallenspiel Bahrenfeld', 'type' => 'convention', 'address' => 'Schnackenburgallee 20', 'plz' => '22525', 'lat' => 53.5685, 'lng' => 9.9250,
                'desc' => 'Event hall in Bahrenfeld for conventions and games days: 600 square metres on one level, a stage and a bar.',
                'meta' => ['fee' => 'Rentable by the day for conventions and games days',
                    'overlap' => 'Set-up starts at 08:00; cars can unload at the hall door until 10:00.'],
                'managed' => true],
            ['name' => 'Spielkontor Ottensen', 'type' => 'flgs', 'address' => 'Ottenser Hauptstr. 42', 'plz' => '22769', 'lat' => 53.5545, 'lng' => 9.9305,
                'desc' => 'Independent game store in Ottensen with a focus on strategy games and a used-games shelf.',
                'managed' => true],
        ],
        'München' => [
            // Real places.
            ['name' => 'Englischer Garten (Chinesischer Turm)', 'type' => 'other', 'address' => 'Englischer Garten 3', 'plz' => '80538', 'lat' => 48.1645, 'lng' => 11.5915,
                'desc' => 'One of the largest city parks in the world. In summer the meadows around the Chinese Tower are a favourite spot for open-air games.'],
            ['name' => 'Münchner Stadtbibliothek', 'type' => 'library', 'address' => 'Bavariaring 7', 'plz' => '80336', 'lat' => 48.1285, 'lng' => 11.5655,
                'desc' => 'Munich\'s public library in the Gasteig HP8 cultural centre, a short walk from the Sendlinger Tor.',
                'website' => 'https://www.muenchner-stadtbibliothek.de'],
            // Invented places, complete with how a game fits there.
            ['name' => 'Spielcafé Schwabing', 'type' => 'cafe', 'address' => 'Leopoldstr. 30', 'plz' => '80802', 'lat' => 48.1605, 'lng' => 11.5860,
                'desc' => 'Board-game café on Leopoldstraße with a balcony for summer evenings.',
                'meta' => ['fee' => '€3 table fee per person', 'rules' => 'Games stay in the café — please return boxes to the shelf.']],
            ['name' => 'Glockenbach Brettspielbar', 'type' => 'bar', 'address' => 'Klenzestr. 12', 'plz' => '80469', 'lat' => 48.1275, 'lng' => 11.5670,
                'desc' => 'Games bar in the Glockenbachviertel: candles, long tables and a shelf that leans towards strategy.'],
            ['name' => 'Maxvorstadt Tabletop Club', 'type' => 'community_center', 'address' => 'Amalienstr. 20', 'plz' => '80333', 'lat' => 48.1515, 'lng' => 11.5730,
                'desc' => 'Student-run games club near the universities; open night every Thursday during term.'],
            ['name' => 'Haidhausen Spieletreff', 'type' => 'community_center', 'address' => 'Weißenburger Str. 8', 'plz' => '81667', 'lat' => 48.1320, 'lng' => 11.5940,
                'desc' => 'Games afternoon in Haidhausen\'s neighbourhood centre, Sundays from 14:00.'],
            ['name' => 'Sendlinger Spieleabend', 'type' => 'bar', 'address' => 'Sendlinger Str. 30', 'plz' => '80331', 'lat' => 48.1310, 'lng' => 11.5655,
                'desc' => 'Bar near Sendlinger Tor with a cellar room kept for games nights.'],
            ['name' => 'Isar Board Game Café', 'type' => 'cafe', 'address' => 'Thalkirchner Str. 15', 'plz' => '80337', 'lat' => 48.1285, 'lng' => 11.5620,
                'desc' => 'Board-game café a few steps from the Isar with a large terrace and a serious two-player shelf.',
                'meta' => ['fee' => '€4 per person for the whole day, drinks extra', 'rules' => 'Outside food is fine; please clear your table when you leave.'],
                'managed' => true],
            ['name' => 'Neuhausen Brettspielrunde', 'type' => 'community_center', 'address' => 'Nymphenburger Str. 40', 'plz' => '80335', 'lat' => 48.1525, 'lng' => 11.5445,
                'desc' => 'Weekly board game round in Neuhausen, hosted in a parish hall; newcomers welcome.'],
            ['name' => 'Bogenhausen Game Night', 'type' => 'bar', 'address' => 'Ismaninger Str. 50', 'plz' => '81675', 'lat' => 48.1425, 'lng' => 11.6130,
                'desc' => 'Neighbourhood bar in Bogenhausen with a quiet corner for games on Monday nights.'],
            ['name' => 'Pasing Spieletreff', 'type' => 'flgs', 'address' => 'Bodenseestr. 10', 'plz' => '81243', 'lat' => 48.1405, 'lng' => 11.4580,
                'desc' => 'Game store near Pasing station with two tables and a monthly used-games market.'],
            ['name' => 'Olympia Spielewelt', 'type' => 'convention', 'address' => 'Lerchenauer Str. 5', 'plz' => '80809', 'lat' => 48.1745, 'lng' => 11.5525,
                'desc' => 'Event space by the Olympiapark for conventions and large games days: two halls, a stage and a terrace.',
                'meta' => ['fee' => 'Rentable by the day for conventions and games days',
                    'overlap' => 'The smaller hall is booked most Saturdays; the terrace is open in summer.'],
                'managed' => true],
            ['name' => 'Die Spielkammer', 'type' => 'flgs', 'address' => 'Türkenstr. 50', 'plz' => '80799', 'lat' => 48.1585, 'lng' => 11.5785,
                'desc' => 'Role-playing and board game shop in the Maxvorstadt; basement tables for drop-in one-shots.',
                'managed' => true],
            ['name' => 'Spielzimmer Giesing', 'type' => 'community_center', 'address' => 'Heiligkreuzstr. 6', 'plz' => '81549', 'lat' => 48.1180, 'lng' => 11.5900,
                'desc' => 'Monthly games afternoon in Giesing for families and anyone who prefers shorter games.'],
        ],
    ];

    /**
     * The demo's events: registered, ticketed get-togethers that host
     * several tables (one table = one game under the event). Until
     * 2026-12-06 the only demo events were the badge cohort's fixtures.
     *
     * Dates are relative to now (K014): `days` are the days from today the
     * event starts and ends; `registration` is [days from today it opened
     * (negative: past), days before the event it closes]. Fees are cents.
     * `venue` names an entry of VENUES in the same city; the event mirrors
     * the place as an organizer would type it. Currency symbols are kept
     * out of the copy on purpose: the page prints the figure.
     *
     * A schedule entry names its day by index (0: the first day) and a
     * time; the date label is computed from the event's dates at seed time.
     * `registrations` is how many demo members registered; a paid event's
     * rows cover paid, pending and cancelled-with-refund.
     *
     * @var list<array{city: string, venue: string, type: string, language: string, status: string, name: string, short: string, about: string, days: array{int, int}, max: int, fee: int, early_bird?: int, featured?: bool, registration: array{int, int}, phone: ?string, rules: list<string>, schedule: list<array{day: int, time: string, title: string}>, announcements: list<array{pinned: bool, visibility: string, title: string, content: string}>, registrations: int}>
     */
    private const EVENTS = [
        [
            'city' => 'Berlin', 'venue' => 'Freiraum', 'type' => 'convention', 'language' => 'en', 'status' => 'registration_open',
            'name' => 'Spree Spiele Con',
            'short' => 'A free two-day community convention in Friedrichshain: hosted tables from heavy Euros to party games, a bring-and-swap shelf and a raffle on Sunday evening.',
            'about' => 'Doors open at 10:00 on both days. Hosts run four-hour tables in three slots; registered guests pick their tables from the event page a week before. The bar serves drinks and snacks all weekend, the swap shelf is open the whole time, and for the raffle on Sunday at 18:00 you have to be in the room to win.',
            'days' => [45, 46], 'max' => 120, 'fee' => 0, 'registration' => [-14, 2], 'phone' => '+49301234567',
            'rules' => [
                'The X-Card is on every table: tap it and the scene stops, no questions asked.',
                'Outside drinks stay in the bag; the bar is how the space pays its rent.',
                'Swap shelf: bring a game, take a game, and write both in the book.',
            ],
            'schedule' => [
                ['day' => 0, 'time' => '10:00', 'title' => 'Doors open, table sign-up and swap shelf'],
                ['day' => 0, 'time' => '11:00', 'title' => 'Slot 1: morning tables'],
                ['day' => 0, 'time' => '15:00', 'title' => 'Slot 2: afternoon tables'],
                ['day' => 0, 'time' => '19:00', 'title' => 'Slot 3: long games into the night'],
                ['day' => 1, 'time' => '11:00', 'title' => 'Slot 4: family tables and teaching rounds'],
                ['day' => 1, 'time' => '18:00', 'title' => 'Raffle and closing circle'],
            ],
            'announcements' => [
                ['pinned' => true, 'visibility' => 'all', 'title' => 'Table sign-up opens on Saturday', 'content' => 'Registered guests pick their tables from this page a week before the convention. Every table has a host who teaches.'],
                ['pinned' => false, 'visibility' => 'registered', 'title' => 'What to bring', 'content' => 'Your confirmation e-mail, a cup for the water tap, and a game for the swap shelf if you have one to spare.'],
            ],
            'registrations' => 14,
        ],
        [
            'city' => 'Hamburg', 'venue' => 'Hallenspiel Bahrenfeld', 'type' => 'convention', 'language' => 'en', 'status' => 'registration_open',
            'name' => 'Elbe Con',
            'short' => 'A ticketed two-day convention in Bahrenfeld: hosted tables across two days, a tournament track and a designer alley.',
            'about' => 'Your ticket covers both days. Tables are hosted by local organizers; pick your seats after you register, and early birds pay less until two weeks before. The tournament track needs a separate sign-up at the door, and the designer alley is open to everyone with a ticket.',
            'days' => [30, 31], 'max' => 200, 'fee' => 4500, 'early_bird' => 1500, 'featured' => true, 'registration' => [-14, 3], 'phone' => '+494012345678',
            'rules' => [
                'Tickets are personal and checked at the door.',
                'Tournament sign-up opens at 09:00 on Saturday, at the track desk.',
                'Refunds are possible until seven days before the event.',
            ],
            'schedule' => [
                ['day' => 0, 'time' => '09:00', 'title' => 'Badge pickup and tournament sign-up'],
                ['day' => 0, 'time' => '10:00', 'title' => 'Doors open, hosted tables and designer alley'],
                ['day' => 1, 'time' => '11:00', 'title' => 'Tournament finals'],
                ['day' => 1, 'time' => '17:00', 'title' => 'Closing and awards'],
            ],
            'announcements' => [
                ['pinned' => true, 'visibility' => 'all', 'title' => 'Early-bird pricing ends two weeks before', 'content' => 'Register by then and the discount is taken off the ticket price at checkout. The page shows the current price.'],
                ['pinned' => false, 'visibility' => 'registered', 'title' => 'Picking your seats', 'content' => 'Seat selection opens for registered guests one week before the convention. You will get a notification here.'],
            ],
            'registrations' => 9,
        ],
        [
            'city' => 'München', 'venue' => 'Glockenbach Brettspielbar', 'type' => 'social', 'language' => 'de', 'status' => 'registration_open',
            'name' => 'Glockenbach Spieleabend',
            'short' => 'Ein lockerer Spieleabend in der Glockenbach-Brettspielbar: Lange Tische, eine Spielewand und Leute, die gerne erklären.',
            'about' => 'Ab 19:00 Uhr sind die Tische für uns reserviert. Bring Dein Lieblingsspiel mit oder such Dir eins von der Wand — jedes Spiel wird erklärt. Der Abend ist kostenlos, um eine Spende für den Raum wird gebeten. Wer angemeldet ist, bekommt vorab einen Platz; ohne Anmeldung geht es, solange Plätze frei sind.',
            'days' => [12, 12], 'max' => 40, 'fee' => 0, 'registration' => [-10, 0], 'phone' => '+498912345678',
            'rules' => [
                'Reservierte Tische gelten bis 19:30 Uhr — danach werden freie Plätze weitergegeben.',
                'Bitte bestell an der Bar: der Raum wird über die Getränke finanziert.',
                'Die X-Card liegt auf jedem Tisch — ein Fingertipp genügt.',
            ],
            'schedule' => [
                ['day' => 0, 'time' => '19:00', 'title' => 'Türen auf, erste Runden'],
                ['day' => 0, 'time' => '21:00', 'title' => 'Zweite Runde und lange Spiele'],
            ],
            'announcements' => [
                ['pinned' => true, 'visibility' => 'all', 'title' => 'Anmeldung und Platzreservierung', 'content' => 'Angemeldet heißt: Bis 19:30 Uhr ist Dein Platz sicher. Danach geht es auch ohne Anmeldung, solange etwas frei ist.'],
                ['pinned' => false, 'visibility' => 'registered', 'title' => 'Was Du mitbringen kannst', 'content' => 'Ein Spiel, das Du loswerden willst, für den Tauschtisch. Und Durst.'],
            ],
            'registrations' => 38,
        ],
        [
            'city' => 'Berlin', 'venue' => 'Lichtenberg Boardgame Meet', 'type' => 'game_day', 'language' => 'de', 'status' => 'published',
            'name' => 'Lichtenberg Spieltag',
            'short' => 'Ein Spieltag im Lichtenberg Boardgame Meet: offene Tische für Familien am Nachmittag, abends ein langer Strategie-Slot.',
            'about' => 'Der Spieltag läuft von 14:00 bis 22:00 Uhr. Nachmittags stehen Familienspiele und kurze Runden im Vordergrund, ab 18:00 Uhr gibt es einen langen Slot für Strategen. Der Eintritt ist frei, um Anmeldung wird gebeten, damit die Tische geplant werden können. Die Anmeldung öffnet in etwa einer Woche.',
            'days' => [60, 60], 'max' => 30, 'fee' => 0, 'registration' => [10, 1], 'phone' => null,
            'rules' => [
                'Jeder Tisch hat einen Game Master, der erklärt.',
                'Kinder sind willkommen — am Nachmittag mit, abends bitte erst ab 16.',
            ],
            'schedule' => [
                ['day' => 0, 'time' => '14:00', 'title' => 'Türen auf, Familienspiele'],
                ['day' => 0, 'time' => '18:00', 'title' => 'Langer Slot für Strategen'],
                ['day' => 0, 'time' => '22:00', 'title' => 'Ende'],
            ],
            'announcements' => [
                ['pinned' => true, 'visibility' => 'all', 'title' => 'Die Anmeldung öffnet nächste Woche', 'content' => 'Der Spieltag ist kostenlos. Über die Anmeldung planen wir die Tische — es lohnt sich, früh dabei zu sein.'],
                ['pinned' => false, 'visibility' => 'registered', 'title' => 'Vor dem Spieltag', 'content' => 'Hier steht eine Woche vorher, welche Spiele auf welchem Tisch laufen.'],
            ],
            'registrations' => 0,
        ],
    ];

    /**
     * Player bios, in their own voice: what they like at the table and what
     * they bring to it. `{city}` is the member's demo city.
     *
     * @var list<string>
     */
    private const PLAYER_BIOS = [
        'A {city}-based euro gamer: heavy strategy on Thursdays, party games when the group is mixed. Always up for a teach.',
        'Co-op fan with a soft spot for deck-builders and anything with a campaign sheet.',
        'I host more than I play these days — ask me about beginner-friendly tables.',
        'Two-player games specialist; my partner and I are forever hunting the perfect duel.',
        'Warhammer refugee rediscovering tabletop through narrative campaigns.',
        'Here for the long campaigns: political intrigue, maps, and a group that actually shows up.',
        'Party game instigator. If there is a loud table laughing, that is probably us.',
        'Old-school dungeon crawler: graph paper, minis, and no map for the players.',
        'Designer and illustrator who plays games to steal ideas for layouts.',
        'Parent of two; I mostly get to play at afternoon family tables, and I love it.',
        'New to the hobby since moving from Lisbon; still learning what a "cube" is.',
        'TTRPG first, board games second. I will play anything with a good story.',
        'Sudoku brain: I like tight engine builders and a rules teach that respects my time.',
        'Weekly games-night regular at my local café; the staff know my order.',
        'Improviser and Game Master; I run one-shots where the dice are mostly a formality.',
        'Collecting old Avalon Hill games I never get to play. Maybe here?',
        'I prefer campaigns to one-offs: I like a character that grows.',
        'Quiet strategist. I will not say much, but I will win the long game.',
        'I bring snacks. Good ones. That is my role at the table.',
        'Retired teacher running a neighbourhood games afternoon for all ages.',
        'Horror and investigation games are my thing — the darker, the better.',
        'Weekend convention volunteer; weekdays are for two-player games with my kid.',
        'Translator who collects bilingual editions; ask me about rulebook translations gone wrong.',
        'Player, not a host — but I never cancel, and I always bring a game.',
    ];

    // ── Runtime state ──────────────────────────────────────────────

    /** @var array<string, string[]> city => location IDs */
    private array $locationsByCity = [];

    /** @var string[] all user IDs */
    /** @var array<int, string> */
    private array $allUserIds = [];

    /** @var array{city: string, id: string}[] */
    private array $gmInfo = [];

    /** @var string[] player-only user IDs */
    private array $playerIds = [];

    /** @var array<int, array{id:string,name:string,min:int,max:int,dur:int}> weighted board game pool */
    private array $boardGamePool = [];

    /** @var array<int, array{id:string,name:string,min:int,max:int}> weighted TTRPG pool */
    private array $ttrpgPool = [];

    /** @var array<string, string> user ID => GM profile ID */
    private array $gmProfileIds = [];

    /** @var array<string, string[]> user ID => follower user IDs */
    /** @var array<string, array<int, string>> */
    private array $gmFollowers = [];

    /** @var list<array{game_id: string, owner_id: string, participant_ids: array<string>, language: string, is_session_zero: bool, campaign_id: string|null}> completed games eligible for reviews */
    private array $completedGames = [];

    /** @var list<array{game_id: string, owner_id: string, reported_id: string, attendance: string}> completed games needing attendance reports */
    private array $attendanceReportQueue = [];

    /** @var list<array{game_id: string, owner_id: string}> scheduled board game sessions needing short links */
    private array $scheduledBoardGames = [];

    /** @var list<array{game_id: string, owner_id: string}> campaign session games eligible for short links */
    private array $campaignSessionGames = [];

    /** @var list<array{game_id: string, owner_id: string, language: string, participant_ids: array<string>}> completed session zero game IDs for survey seeding */
    /** @var list<array{game_id: string, campaign_id: string, owner_id: string, body: string}> queued journal recaps */
    private array $recapQueue = [];

    /** @var list<array{campaign_id: string, owner_id: string, participant_ids: array<string>, language: string}> campaigns eligible for reviews */
    private array $completedCampaignsForReview = [];

    /** @var array<string, string> user ID => assigned city */
    private array $userCityMap = [];

    /** @var array<string, City> demo city => its hub, resolved on first use */
    private array $homeHubs = [];

    /** @var array<string, list<array{name: string, cell: string}>> demo city => its districts, one per cell, built on first use */
    private array $districtsByCity = [];

    /** @var array<string, list<string>> demo city => ids of the venues that get a manager once the organizers exist */
    private array $managedVenueIds = [];

    /** @var array<string, array<string, string>> demo city => venue name => its id */
    private array $venueIdsByName = [];

    /** @var list<string> confirmed registrations of demo events, for the bell */
    private array $eventRegistrationIds = [];

    /** @var list<string> public announcements of demo events, for the bell */
    private array $eventAnnouncementIds = [];

    /** @var list<array{charter_id: string, campaign_id: string, user_id: string}> charters written, and a player each is told of */
    private array $charterSamples = [];

    /** @var list<string> charters every player signed, which carry the countersignature */
    private array $fullySignedCharters = [];

    /** @var list<array{game_id: string, user_id: string, recipient_id: string, bulletin_id: string}> bulletins written, by whom, and who is told */
    private array $bulletinSamples = [];

    /** @var array<string, int> table => row count for dry-run summary */
    private array $dryCounts = [];

    /** @var string[] resolved board game system IDs (flat, for user preferences) */
    private array $resolvedBoardIds = [];

    /** @var string[] resolved TTRPG system IDs (flat, for user preferences) */
    private array $resolvedTtrpgIds = [];

    /** @var array<int, array{game_id: string, game_system_id: string}> in-memory game_game_system pivot pairs harvested by dryInsertMany() (S06: games.game_system_id dropped) */
    private array $pendingGameSystemPivots = [];

    /** @var array<int, array{campaign_id: string, game_system_id: string}> in-memory campaign_game_system pivot pairs harvested by dryInsertMany() (S06: campaigns.game_system_id dropped) */
    private array $pendingCampaignSystemPivots = [];

    /** @var array<string, string> user ID => email (for invitee_email on friend_invite/email_invite) */
    private array $userEmailMap = [];

    /** @var array<string, string> user ID => display name (avoids per-GM User::find queries) */
    private array $userNameMap = [];

    /** @var array<string, Location|null> location ID => cached Location model */
    private array $locationCache = [];

    private int $totalUsers;

    private int $totalGms;

    private int $totalSubscribers;

    /** @var array{paid: int, comp: int, free: int} what the demo game masters hold, for the summary */
    private array $membershipCounts = ['paid' => 0, 'comp' => 0, 'free' => 0];

    /** @var bool dry-run mode: simulate without DB writes */
    private bool $dryRun = false;

    // ── Name pools ─────────────────────────────────────────────────

    private const FIRST_FEMALE = [
        'Anna', 'Marie', 'Sophie', 'Emma', 'Hannah', 'Mia', 'Lena', 'Laura', 'Julia', 'Sarah',
        'Katharina', 'Lisa', 'Eva', 'Nina', 'Clara', 'Lea', 'Lina', 'Maja', 'Helena', 'Franziska',
        'Jennifer', 'Nicole', 'Sandra', 'Petra', 'Monika', 'Katrin', 'Ines', 'Tanja', 'Stefanie',
        'Andrea', 'Melanie', 'Bianca', 'Sylvia', 'Corinna', 'Diana', 'Elena', 'Isabella', 'Lara',
        'Nora', 'Charlotte', 'Emilia', 'Greta', 'Mathilda', 'Ida', 'Lotte', 'Pauline', 'Theresa',
        'Josefine', 'Luisa', 'Amelie', 'Pia', 'Finja', 'Zoe', 'Mila', 'Leona', 'Thea', 'Annika',
    ];

    private const FIRST_MALE = [
        'Alexander', 'Maximilian', 'Paul', 'Leon', 'Felix', 'Lukas', 'David', 'Jonas', 'Julian',
        'Marco', 'Stefan', 'Thomas', 'Christian', 'Daniel', 'Patrick', 'Martin', 'Michael',
        'Andreas', 'Markus', 'Peter', 'Frank', 'Robert', 'Sebastian', 'Florian', 'Tobias',
        'Benjamin', 'Jan', 'Philipp', 'Simon', 'Niklas', 'Moritz', 'Finn', 'Luis', 'Tim',
        'Liam', 'Noah', 'Anton', 'Friedrich', 'Karl', 'Otto', 'Richard', 'Emil', 'Oskar',
        'Bruno', 'Henrik', 'Johannes', 'Konstantin', 'Viktor', 'Gregor', 'Arthur', 'Levin',
    ];

    private const LAST_NAMES = [
        'Müller', 'Schmidt', 'Schneider', 'Fischer', 'Weber', 'Meyer', 'Wagner', 'Becker',
        'Schulz', 'Hoffmann', 'Koch', 'Richter', 'Wolf', 'Klein', 'Schröder', 'Neumann',
        'Schwarz', 'Braun', 'Zimmermann', 'Krüger', 'Huber', 'Maier', 'Lehmann', 'Hartmann',
        'Werner', 'Lange', 'Schäfer', 'Schulte', 'Böhm', 'Vogt', 'Keller', 'Graf', 'Baumann',
        'Schuster', 'Lang', 'Herrmann', 'Fuchs', 'Peters', 'Berger', 'Schubert', 'Roth',
        'Beck', 'Engel', 'Horn', 'Busch', 'Berg', 'Möller', 'Pohl', 'Kraft', 'Stein',
    ];

    /**
     * Board games to look up by slug from the database.
     * Weight (w) controls how often each game is picked relative to others.
     * Player counts and play times come from the DB record when available,
     * with the values below as fallbacks.
     */
    public const BOARD_GAME_SLUGS = [
        // weight 5 — casual staples everyone plays
        'catan' => ['min' => 3, 'max' => 4, 'dur' => 120, 'w' => 5],
        'carcassonne' => ['min' => 2, 'max' => 5, 'dur' => 45,  'w' => 5],
        'ticket-to-ride' => ['min' => 2, 'max' => 5, 'dur' => 60,  'w' => 5],
        'pandemic' => ['min' => 2, 'max' => 4, 'dur' => 45,  'w' => 5],
        'codenames' => ['min' => 2, 'max' => 8, 'dur' => 15,  'w' => 5],
        // weight 4 — popular modern
        'azul' => ['min' => 2, 'max' => 4, 'dur' => 45,  'w' => 4],
        '7-wonders' => ['min' => 2, 'max' => 7, 'dur' => 30,  'w' => 4],
        'dominion' => ['min' => 2, 'max' => 4, 'dur' => 30,  'w' => 4],
        'wingspan' => ['min' => 1, 'max' => 5, 'dur' => 70,  'w' => 4],
        'scythe' => ['min' => 1, 'max' => 5, 'dur' => 115, 'w' => 4],
        'king-of-tokyo' => ['min' => 2, 'max' => 6, 'dur' => 30,  'w' => 4],
        // weight 3 — hobby staples
        'everdell' => ['min' => 1, 'max' => 4, 'dur' => 80,  'w' => 3],
        'spirit-island' => ['min' => 1, 'max' => 4, 'dur' => 120, 'w' => 3],
        'agricola' => ['min' => 1, 'max' => 5, 'dur' => 150, 'w' => 3],
        'stone-age' => ['min' => 2, 'max' => 4, 'dur' => 90,  'w' => 3],
        'power-grid' => ['min' => 2, 'max' => 6, 'dur' => 120, 'w' => 3],
        'betrayal-at-house-on-the-hill' => ['min' => 3, 'max' => 6, 'dur' => 60, 'w' => 3],
        'dune-imperium' => ['min' => 1, 'max' => 4, 'dur' => 120, 'w' => 3],
        'nemesis' => ['min' => 1, 'max' => 5, 'dur' => 180, 'w' => 3],
        // weight 2 — heavy / niche
        'brass-birmingham' => ['min' => 2, 'max' => 4, 'dur' => 120, 'w' => 2],
        'gloomhaven' => ['min' => 1, 'max' => 4, 'dur' => 120, 'w' => 2],
        'the-castles-of-burgundy' => ['min' => 2, 'max' => 4, 'dur' => 90,  'w' => 2],
        'gloomhaven-jaws-of-the-lion' => ['min' => 1, 'max' => 4, 'dur' => 120, 'w' => 2],
        'marvel-champions-the-card-game' => ['min' => 1, 'max' => 4, 'dur' => 90,  'w' => 2],
        'terra-mystica' => ['min' => 2, 'max' => 5, 'dur' => 150, 'w' => 2],
        'crokinole' => ['min' => 2, 'max' => 4, 'dur' => 30,  'w' => 2],
        'caverna-the-cave-farmers' => ['min' => 1, 'max' => 7, 'dur' => 210, 'w' => 2],
        // extra slug-only entries
        'eldritch-horror' => ['min' => 1, 'max' => 4, 'dur' => 120, 'w' => 3],
        'small-world' => ['min' => 2, 'max' => 4, 'dur' => 90,  'w' => 3],
        'gaia-project' => ['min' => 1, 'max' => 4, 'dur' => 150, 'w' => 2],
    ];

    /**
     * TTRPGs to look up by slug from the database.
     * Weight (w) controls how often each system is picked.
     */
    public const TTRPG_SLUGS = [
        // weight 6 — the biggest
        'dungeons-and-dragons-5e' => ['min' => 3, 'max' => 7, 'w' => 6],
        // weight 5 — the big three minus D&D
        'pathfinder-2e' => ['min' => 3, 'max' => 6, 'w' => 5],
        'call-of-cthulhu' => ['min' => 3, 'max' => 6, 'w' => 5],
        'vampire-the-masquerade-5e' => ['min' => 3, 'max' => 5, 'w' => 5],
        // weight 4 — popular modern
        'blades-in-the-dark' => ['min' => 3, 'max' => 5, 'w' => 4],
        'shadowdark-rpg' => ['min' => 3, 'max' => 6, 'w' => 4],
        'daggerheart' => ['min' => 3, 'max' => 6, 'w' => 4],
        'savage-worlds' => ['min' => 3, 'max' => 5, 'w' => 4],
        // weight 3 — niche but active
        'delta-green' => ['min' => 3, 'max' => 5, 'w' => 3],
        'monster-of-the-week' => ['min' => 3, 'max' => 5, 'w' => 3],
        'fabula-ultima' => ['min' => 3, 'max' => 5, 'w' => 3],
        'cyberpunk-red' => ['min' => 3, 'max' => 5, 'w' => 3],
        // weight 2 — smaller communities
        'alien-the-roleplaying-game' => ['min' => 1, 'max' => 5, 'w' => 2],
        'warhammer-fantasy-roleplay' => ['min' => 3, 'max' => 5, 'w' => 2],
        'mork-borg' => ['min' => 3, 'max' => 6, 'w' => 2],
        'old-school-essentials' => ['min' => 3, 'max' => 6, 'w' => 2],
        'forbidden-lands' => ['min' => 2, 'max' => 6, 'w' => 2],
        'dragonbane' => ['min' => 1, 'max' => 6, 'w' => 2],
        'fate' => ['min' => 2, 'max' => 5, 'w' => 2],
        'mutant-year-zero' => ['min' => 2, 'max' => 6, 'w' => 2],
        'pirate-borg' => ['min' => 2, 'max' => 6, 'w' => 2],
        'tales-of-the-valiant' => ['min' => 3, 'max' => 5, 'w' => 2],
        // extra slug-only entries
        'starfinder' => ['min' => 3, 'max' => 6, 'w' => 3],
        'star-wars-5e' => ['min' => 3, 'max' => 6, 'w' => 2],
        'the-one-ring-2e' => ['min' => 3, 'max' => 5, 'w' => 2],
    ];

    /** @var array<string, string[]> Campaign names keyed by language */
    private const CAMPAIGN_NAMES = [
        'en' => [
            'Storm King\'s Thunder', 'Curse of Strahd', 'Lost Mine of Phandelver',
            'Waterdeep: Dragon Heist', 'Hoard of the Dragon Queen',
            'Shadows of Berlin', 'The Haunting of Hamburg', 'Munich by Night',
            'Operation: FALLGATE', 'The Darkening Tower', 'Age of Umbra',
            'Rebellion in the Ruins', 'Crimson Veil', 'The Last Protocol',
            'Sundered Realms', 'Ironwood Legacy', 'Echoes of the Void',
            'Neon Underground', 'Wild Frontier', 'The Burning Wheel',
        ],
        'de' => [
            'Sturmriesen Zorn', 'Strahds Fluch', 'Verlorene Mine von Phandelver',
            'Tiefwasser: Drachenraub', 'Der Hort der Drachenkönigin',
            'Schatten über Berlin', 'Das Spukhaus von Hamburg', 'München bei Nacht',
            'Operation: FALLGATE', 'Der verdunkelnde Turm', 'Zeitalter des Schattens',
            'Rebellion in den Ruinen', 'Purpurvorhang', 'Das letzte Protokoll',
            'Gespaltene Reiche', 'Eisenholz-Vermächtnis', 'Echos der Leere',
            'Neon-Untergrund', 'Wilde Grenze', 'Das brennende Rad',
        ],
    ];

    /** @var array<string, string[]> Recaps keyed by language */
    private const RECAPS = [
        'en' => [
            'Great game! Everyone was engaged and we finished. Looking forward to the next one.',
            'Fantastic evening — the highlight was the final round where everything came together.',
            'Close game, the winner was decided in the last turn. Well played by everyone.',
            'Wonderful group, very cooperative spirit. Beat the scenario on expert difficulty.',
            'Good game despite a slow start. Picked up after round two and everyone had a blast.',
            'New players picked up the rules quickly. Welcome to the group!',
            'Long but rewarding game. Thanks for staying focused everyone!',
            'Lighthearted fun evening with lots of laughs. Exactly what game nights should be.',
            'Tense final round — came down to one die roll. What a finish!',
            'Solid group, good sportsmanship. Already planning the rematch.',
        ],
        'de' => [
            'Tolle Runde! Alle waren voll dabei. Hat riesigen Spaß gemacht, freue mich auf das nächste Mal.',
            'Super Abend — das Highlight war die letzte Runde, da kam alles zusammen.',
            'Knappes Spiel, der Sieger wurde in der letzten Runde entschieden. Gut gespielt!',
            'Wunderbare Gruppe, sehr kooperativ. Das Szenario auf Experte geschafft!',
            'Guter Abend trotz holprigem Start. Nach Runde zwei lief es richtig gut.',
            'Neue Spieler haben die Regeln schnell kapiert. Willkommen in der Gruppe!',
            'Lange aber lohnende Runde. Danke für die Konzentration!',
            'Lockerer Abend mit vielen Lachern. Genau so muss ein Spieleabend sein.',
            'Spannende letzte Runde — es kam auf einen Würfelwurf an. Wahnsinn!',
            'Solide Truppe, fair gespielt. Revanche ist schon geplant.',
        ],
    ];

    /** @var array<string, string[]> Review bodies keyed by language */
    private const REVIEW_BODIES = [
        'en' => [
            'Great GM, kept the game moving and made sure everyone was included.',
            'Really enjoyed the game. Good pacing and clear rule explanations.',
            'Excellent atmosphere and storytelling. Would definitely play again!',
            'Had a lot of fun. Patient with new players and very engaging.',
            'Well-prepared game with nice touches. Recommended!',
            'Good balance of roleplay and mechanics. Thoroughly enjoyed it.',
            'Creative encounters and great NPC voices. A memorable game.',
            'Welcoming and inclusive. Felt comfortable even as a first-time player.',
            'Solid game, good energy. A few pacing issues but overall great.',
            'Knows the rules inside out but keeps things moving. Great facilitator.',
        ],
        'de' => [
            'Toller Game Master, hat das Tempo gut gehalten und alle eingebunden.',
            'Runde hat großen Spaß gemacht. Gutes Tempo und klare Regelerklärungen.',
            'Tolle Atmosphäre und Erzählung. Würde jederzeit wieder mitspielen!',
            'Hatte viel Spaß. Geduldig mit neuen Spielern und sehr engagiert.',
            'Gut vorbereitete Runde mit schönen Details. Sehr empfehlenswert!',
            'Gute Balance zwischen Rollenspiel und Mechaniken. Hat mir sehr gefallen.',
            'Kreative Begegnungen und tolle NPC-Stimmen. Ein unvergesslicher Abend.',
            'Willkommen und inklusiv. Hab mich als Neuling wohlgefühlt.',
            'Solide Runde, gute Energie. Ein paar Tempoprobleme, aber insgesamt super.',
            'Kennt die Regeln in- und auswendig, aber treibt die Geschichte voran. Toll.',
        ],
    ];

    /** @var array<string, string[]> Session-zero review bodies (setup/expectations, not gameplay) */
    private const SESSION_ZERO_REVIEW_BODIES = [
        'en' => [
            'Great session zero. Everyone felt comfortable sharing boundaries.',
            'Well-organized character creation and expectations discussion.',
            'Clear safety tools explained. Good start to the campaign!',
            'Helpful introduction to the campaign theme and tone.',
            'Welcoming atmosphere for discussing character concepts and backstories.',
            'Thorough session zero — covered lines, veils, and expectations thoroughly.',
            'Good communication of house rules and campaign expectations.',
            'Smooth session zero. Got everyone on the same page quickly.',
        ],
        'de' => [
            'Tolle Session Zero. Alle konnten ihre Grenzen teilen.',
            'Gut organisierte Charaktererstellung und Erwartungsbesprechung.',
            'Sicherheitstools wurden klar erklärt. Guter Kampagnenstart!',
            'Hilfreiche Einführung in Kampagnenthema und Tonfall.',
            'Willkommene Atmosphäre für Charakterkonzepte und Hintergründe.',
            'Gründliche Session Zero — Lines, Veils und Erwartungen gut abgedeckt.',
            'Gute Kommunikation von Hausregeln und Kampagnen-Erwartungen.',
            'Runde Session Zero. Alle waren schnell auf demselben Stand.',
        ],
    ];

    /** @var array<string, string[]> Session-name suffixes keyed by language */
    private const SESSION_SUFFIXES = [
        'en' => ['Evening', 'Night', 'Game Night', 'Meetup'],
        'de' => ['Abend', 'Runde', 'Spieleabend', 'Treffen'],
    ];

    /** @var array<string, string[]> Board game session descriptions keyed by language */
    private const BOARD_DESCRIPTIONS = [
        'en' => [
            'Organized board game night. All skill levels welcome.',
            'Board game night featuring a great group. Come join us!',
            'Casual board game evening. Beginners welcome.',
            'Competitive board game night for experienced players.',
            'Friendly board game meetup. Good vibes guaranteed.',
        ],
        'de' => [
            'Organisierter Brettspielabend. Alle Erfahrungsstufen willkommen.',
            'Brettspielabend mit toller Runde. Komm dazu!',
            'Lockerer Brettspielabend. Auch für Anfänger geeignet.',
            'Kompetitives Brettspiel für erfahrene Spieler.',
            'Gemütliches Brettspiel-Treffen. Gute Stimmung garantiert.',
        ],
    ];

    /** @var array<string, string> Session zero descriptions keyed by language */
    private const SESSION_ZERO_DESC = [
        'en' => 'Session zero to discuss expectations, create characters, and set the tone. New players welcome.',
        'de' => 'Session Zero um Erwartungen zu besprechen, Charaktere zu erstellen und den Ton zu setzen. Auch für Neueinsteiger.',
    ];

    /** @var array<string, string[]> Campaign descriptions keyed by language */
    private const CAMPAIGN_DESCRIPTIONS = [
        'en' => [
            'Ongoing campaign with a dedicated group. Looking for committed players.',
            'Long-form campaign with rich story and character development.',
            'Weekly campaign session. Punctuality and engagement appreciated.',
            'Campaign running for several months. Consistent attendance expected.',
        ],
        'de' => [
            'Laufende Kampagne mit einer festen Gruppe. Suche engagierte Spieler.',
            'Langzeit-Kampagne mit reicher Geschichte und Charakterentwicklung.',
            'Wöchentliche Kampagnen-Runde. Pünktlichkeit und Engagement erwünscht.',
            'Kampagne läuft seit mehreren Monaten. Regelmäßige Teilnahme erwartet.',
        ],
    ];

    /** Board-game-appropriate vibe flags (subset of VibeFlag enum values) */
    private const BOARD_VIBE_KEYS = [
        'competitive', 'cooperative', 'tactical', 'lighthearted', 'rules-heavy',
        'rules-light', 'new-player-friendly', 'drop-in-friendly', 'sandbox',
    ];

    /** TTRPG-appropriate vibe flags (subset of VibeFlag enum values) */
    private const TTRPG_VIBE_KEYS = [
        'story-rich', 'roleplay-heavy', 'atmospheric', 'serious', 'lighthearted',
        'horror', 'character-driven', 'exploration', 'tactical', 'combat-focused',
        'roleplay-light', 'new-player-friendly', 'cooperative', 'rule-of-cool',
        'dungeon-crawl', 'theater-of-the-mind', 'rules-as-written',
    ];

    /** @var array<string, string[]> Warm host notes for Gathering-type campaigns, keyed by language */
    private const GATHERING_HOST_NOTES = [
        'en' => [
            'Pull up a chair! We play a mix of light and heavy games — newcomers always welcome.',
            'Casual game night. Bring a game you love or try something from our shelf.',
            'Friendly group, all experience levels. We teach every game we play.',
            'Open table night — drop in, grab a drink, and let us roll some dice.',
        ],
        'de' => [
            'Setz Dich dazu! Wir spielen eine Mischung aus leichten und schweren Spielen — Neueinsteiger sind immer willkommen.',
            'Lockerer Spieleabend. Bring ein Spiel mit oder probier etwas von unserem Regal.',
            'Familiäre Gruppe, alle Erfahrungsstufen. Wir erklären jedes Spiel, das wir spielen.',
            'Offener Spieleabend — komm vorbei, hol Dir etwas zu trinken und wir würfeln.',
        ],
    ];

    private const GM_BIOS = [
        'Veteran TTRPG game master with 10+ years of running campaigns. Love narrative-driven games with deep character work.',
        'Board game enthusiast and organizer hosting weekly public game nights — all skill levels welcome.',
        'Specializing in horror and investigation games. If it\'s dark, I run it.',
        'Story-first GM who loves character drama and player agency.',
        'Tactical combat enthusiast running challenging encounters requiring teamwork.',
        'Sandbox GM — players drive the story, I build the world around their choices.',
        'New-player-focused GM. Love introducing people to the hobby.',
        'Long-term campaign GM with focus on immersive worldbuilding and continuity.',
        'Narrative TTRPG specialist. Investigation and mystery are my favorite genres.',
        'Game organizer running everything from light party games to heavy strategy.',
    ];

    /**
     * Why a demo game master holds a comp grant. The reason is the admin's
     * record of the grant, not something the member reads.
     *
     * @var list<string>
     */
    private const COMP_REASONS = [
        'Runs the weekly open table at a neighbourhood café and brings in new players.',
        'On the programme team of a convention; the membership is the convention\'s thank-you.',
        'Teaches games at a school club and a youth centre.',
        'Translates and reviews the German game-system pages.',
        'Long-time community organiser; comped by the support team.',
    ];

    /** Share of the game masters holding a comp grant (one in this many). */
    private const COMPS_ONE_IN = 20;

    /** Share of the paid members on the annual plan rather than the monthly one, in percent. */
    private const PAID_ANNUAL_PERCENT = 20;

    /** Share of the paid members who have cancelled and keep their benefits until the next billing date, in percent. */
    private const PAID_CANCEL_AT_PERIOD_END_PERCENT = 8;

    /**
     * Memory the seed needs. PHP gives a command 128M by default, and the
     * default scale (10,000 users) exhausts that: a dry run peaks at about
     * 165 MB, nearly all of it in the social graph, which creates and frees
     * some 275,000 small rows.
     */
    private const MEMORY_NEEDED = '512M';

    /**
     * Rows per INSERT. 500 rows leave room for the widest row (a game
     * carries about 45 columns) well inside the driver's 65,535 parameters.
     */
    private const INSERT_BATCH_SIZE = 500;

    /** VAT rate behind the advertised prices (prices include it). */
    private const VAT_RATE = 1.19;

    /**
     * A few league-style play groups, one per hub. Teams is a minor, logged-in
     * surface (D176) whose vocabulary comes from sport leagues; a team here is
     * what a tabletop league fields — a captain and the players who play with
     * them — with none of the jersey and position fields filled.
     *
     * @var list<array{city: string, name: string, language: string, founded: string, colours: array{string, string}, description: array{en: string, de: string}}>
     */
    private const TEAMS = [
        [
            'city' => 'Berlin',
            'name' => 'Kreuzberg Kraken',
            'language' => 'en',
            'founded' => '2022',
            'colours' => ['#1f6f8b', '#f4a259'],
            'description' => [
                'en' => 'Seven friends who met at a pub quiz and stayed for the board games. We field a team in the Berlin league and run an open beginners\' night once a month.',
                'de' => 'Sieben Freundinnen und Freunde, die sich bei einem Kneipenquiz kennengelernt haben und für die Gesellschaftsspiele geblieben sind. Wir stellen ein Team in der Berliner Liga und veranstalten einmal im Monat einen offenen Anfängerabend.',
            ],
        ],
        [
            'city' => 'Hamburg',
            'name' => 'Hafen Hasen',
            'language' => 'de',
            'founded' => '2023',
            'colours' => ['#b23a48', '#f2e8cf'],
            'description' => [
                'en' => 'A cheerful bunch from the north: strategy games in winter, garden games in summer, and a league table that nobody takes too seriously.',
                'de' => 'Ein fröhlicher Haufen aus dem Norden: Strategiespiele im Winter, Gartenspiele im Sommer und eine Ligatabelle, die niemand zu ernst nimmt.',
            ],
        ],
        [
            'city' => 'München',
            'name' => 'Isar Igel',
            'language' => 'de',
            'founded' => '2021',
            'colours' => ['#3a7d44', '#ffe08a'],
            'description' => [
                'en' => 'We meet every other Thursday above a brewery near the river. Heavy on co-operative games, light on house rules; new players get a seat and an introduction.',
                'de' => 'Wir treffen uns jeden zweiten Donnerstag über einer Brauerei am Fluss. Viele kooperative Spiele, wenige Hausregeln; neue Spielerinnen und Spieler bekommen einen Platz und eine Einführung.',
            ],
        ],
    ];

    // =========================================================================
    // MAIN
    // =========================================================================

    public function handle(): int
    {
        // Registration-gated to non-production (AppServiceProvider), but
        // guard here too so direct instantiation can never write the
        // demo cohort (10k users, known-password accounts) against live
        // data — the same defense-in-depth demo:teardown carries.
        if (app()->environment('production', 'prod', 'live', 'staging')) {
            $this->error('demo:seed is a development tool and is disabled in production.');

            return self::FAILURE;
        }

        $this->raiseMemoryLimit();

        $this->totalUsers = (int) $this->option('users');
        $this->totalGms = (int) $this->option('gms');
        $this->totalSubscribers = (int) $this->option('subscribers');
        // filter_var, not a cast: larastan resolves option() by
        // instantiating the command at analysis time, which fails on some
        // PHP builds (CI's) and falls back to a mixed union — (bool) would
        // then trip uselessCast where the resolution DOES work (locally).
        $this->dryRun = filter_var($this->option('dry-run'), FILTER_VALIDATE_BOOLEAN);

        if (! $this->validate()) {
            return self::FAILURE;
        }

        if ($this->dryRun) {
            $this->warn('🔍 DRY RUN — no data will be written to the database.');
            $this->newLine();
        }

        // Suppress all mail — @example.org would bounce
        $this->suppressMail();

        if (! $this->resolveGameSystems()) {
            return self::FAILURE;
        }

        // --cohort-only (2026-11-01 harness report): the badge-cohort
        // contract needs users/GMs, locations, completed sessions (debut,
        // first_seat, organizer-resolved attendance stamps) and the
        // deterministic fixtures — the guarded blocks below are demo NOISE
        // the proof tests never read. Skipping them roughly halves the
        // proof tests' seeding cost; full-scale coverage stays in
        // DemoSeedCommandTest.
        // filter_var over a cast: larastan's option() resolution is runtime-
        // dependent (MEM1509) — a (bool) cast re-trips uselessCast where the
        // resolution succeeds.
        $cohortOnly = filter_var($this->option('cohort-only'), FILTER_VALIDATE_BOOLEAN);

        // Toy/cohort runs take only the 44 curated venues: each location is
        // an Eloquent Location::create (the HasSEO observer adds a seo-row
        // INSERT per location), so the 82 generic venues cost ~250 queries
        // the badge cohort never reads (2026-11-02 harness report; games
        // pick from the curated city pools either way). Full-scale demo
        // environments keep all 126.
        $this->prepareHomeHubs();
        $this->createLocations();
        $this->rememberHomeCells();
        $this->createUsers();
        $this->setupGMs();
        $this->assignVenueManagers();

        if (! $cohortOnly) {
            $this->buildSocialGraph();
            $this->seedUserPreferences();
            $this->seedGmSocialLinks();
            $this->createTeams();
        }

        $this->createCompletedBoardGameSessions();

        if (! $cohortOnly) {
            $this->createScheduledBoardGameSessions();
            $this->createEvents();
        }

        $this->createAttendanceReports();

        if (! $cohortOnly) {
            $this->createReviews();
            $this->createCampaigns();
            $this->createCampaignReviews();
        }

        $this->createBadgeCohortFixtures();

        if (! $cohortOnly) {
            $this->createSessionDebriefings();
            $this->createLinkedAccounts();
            $this->seedActivityLogs();
            $this->createShortLinks();
            $this->assignShortLinkAttribution();
            $this->advanceIdSequence('short_links');
            $this->seedNotifications();
        }

        // populate the canonical game_game_system + campaign_game_system
        // pivots from the just-written anchor columns. Idempotent (ON CONFLICT
        // DO NOTHING) so it stays safe if re-run on a partially-seeded DB.
        $this->syncGameSystemPivots();

        if (! $this->dryRun) {
            $this->updateGmAggregates();

            // D220: journal recaps are written directly (the games.recap
            // projection and the backfill are gone with the legacy recap
            // paths) — campaign sessions only, one-shots get nothing.
            $this->createDemoJournalRecaps();
            $this->enrichCampaigns();
        }

        $this->refreshHubs();
        $this->printSummary();

        return self::SUCCESS;
    }

    /**
     * The memory limit to raise this run to when PHP gave it less than the
     * seed needs ("128M", PHP's default, is not enough for the default
     * scale): so that "php artisan demo:seed" works without a custom
     * php.ini. A higher limit is left as it is, and so is "unlimited" —
     * both give null.
     */
    public static function memoryLimitToRaise(string $current): ?string
    {
        $currentBytes = self::iniBytes(strtoupper(trim($current)));
        $needed = self::iniBytes(self::MEMORY_NEEDED);

        if ($needed === null || $currentBytes === null || $currentBytes >= $needed) {
            return null;
        }

        return self::MEMORY_NEEDED;
    }

    private function raiseMemoryLimit(): void
    {
        $current = strtoupper(trim(ini_get('memory_limit')));
        $raiseTo = self::memoryLimitToRaise($current);

        if ($raiseTo === null) {
            return;
        }

        ini_set('memory_limit', $raiseTo);

        $this->line('Memory limit raised from '.$current.' to '.$raiseTo.' for this run; the default scale needs about 165 MB.');
    }

    /**
     * An ini size such as "128M" or "1G", in bytes; null where the value is
     * not a size or means no limit ("-1").
     */
    private static function iniBytes(string $value): ?int
    {
        if (preg_match('/^(\d+)([KMG])?$/i', $value, $matches) !== 1) {
            return null;
        }

        $units = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3];

        return (int) $matches[1] * $units[strtoupper($matches[2] ?? '')];
    }

    // =========================================================================
    // SETUP
    // =========================================================================

    private function suppressMail(): void
    {
        // Force the array mailer so nothing is actually sent.
        // Also clear any resolved mailer instance so the config sticks.
        app()->forgetInstance('mail.manager');
        app()->forgetInstance('mailer');
        config(['mail.default' => 'array']);
    }

    private function validate(): bool
    {
        if (! $this->dryRun) {
            $existing = User::where('email', 'like', '%@example.org')
                ->where('bio', 'like', '%'.self::MARKER.'%')
                ->exists();

            if ($existing) {
                $this->error('Existing test data found. Run `php artisan demo:teardown` first.');

                return false;
            }
        }

        if (! $this->dryRun) {
            try {
                $hasGmPlan = MembershipType::whereJsonContains('metadata->gm_plan', true)->exists();
                if (! $hasGmPlan) {
                    $this->warn('No GM membership type found. Run MembershipTypeSeeder first.');
                }
            } catch (\Throwable $e) {
                $this->warn('Could not query membership_types: '.$e->getMessage());
            }
        }

        return true;
    }

    // =========================================================================
    // GAME SYSTEMS
    // =========================================================================

    private function resolveGameSystems(): bool
    {
        // Resolve ALL game systems by slug — no hardcoded UUIDs.
        // DB player counts/play times are used when available, fallback to constant values.
        $boardSlugs = self::BOARD_GAME_SLUGS;
        $ttrpgSlugs = self::TTRPG_SLUGS;

        // Batch-query all slugs in one round-trip per type
        $boardRecords = GameSystem::where('type', 'boardgame')
            ->whereIn('slug', array_keys($boardSlugs))
            ->get()
            ->keyBy('slug');

        $ttrpgRecords = GameSystem::where('type', 'ttrpg')
            ->whereIn('slug', array_keys($ttrpgSlugs))
            ->get()
            ->keyBy('slug');

        $resolvedBoard = 0;
        $resolvedTtrpg = 0;
        $missingBoard = [];
        $missingTtrpg = [];

        // Build weighted board game pool from slug-resolved records
        $this->boardGamePool = [];
        foreach ($boardSlugs as $slug => $meta) {
            $gs = $boardRecords->get($slug);
            if ($gs === null) {
                $missingBoard[] = $slug;

                continue;
            }

            $name = $gs->getTranslation('name', 'en');
            $name = is_string($name) && $name !== '' ? $name : $slug;
            $entry = [
                'id' => $gs->id,
                'name' => $name,
                'min' => $gs->min_players ?? $meta['min'],
                'max' => $gs->max_players ?? $meta['max'],
                'dur' => $gs->average_play_time ?? $meta['dur'],
                'w' => $meta['w'],
            ];

            for ($i = 0; $i < $entry['w']; $i++) {
                $this->boardGamePool[] = $entry;
            }
            $this->resolvedBoardIds[] = $gs->id;
            $resolvedBoard++;
        }

        // Build weighted TTRPG pool from slug-resolved records
        $this->ttrpgPool = [];
        foreach ($ttrpgSlugs as $slug => $meta) {
            $gs = $ttrpgRecords->get($slug);
            if ($gs === null) {
                $missingTtrpg[] = $slug;

                continue;
            }

            $name = $gs->getTranslation('name', 'en');
            $name = is_string($name) && $name !== '' ? $name : $slug;
            $entry = [
                'id' => $gs->id,
                'name' => $name,
                'min' => $gs->min_players ?? $meta['min'],
                'max' => $gs->max_players ?? $meta['max'],
                'w' => $meta['w'],
            ];

            for ($i = 0; $i < $entry['w']; $i++) {
                $this->ttrpgPool[] = $entry;
            }
            $this->resolvedTtrpgIds[] = $gs->id;
            $resolvedTtrpg++;
        }

        $this->info('Game systems resolved: '
            .$resolvedBoard.' board, '
            .$resolvedTtrpg.' TTRPG (pools: '
            .count($this->boardGamePool).' / '.count($this->ttrpgPool).' weighted)');

        if ($missingBoard !== []) {
            $this->warn('Board game slugs not found in DB (skipped): '.implode(', ', $missingBoard));
        }
        if ($missingTtrpg !== []) {
            $this->warn('TTRPG slugs not found in DB (skipped): '.implode(', ', $missingTtrpg));
        }

        if ($this->boardGamePool === [] || $this->ttrpgPool === []) {
            // Fail explicitly instead of crashing later with array_rand([]) mid-
            // campaign generation — a partially seeded DB (one type present) is
            // the realistic case and used to surface as an opaque TypeError.
            $this->error(sprintf(
                'Game system pool empty (board resolved: %d, ttrpg resolved: %d). demo:seed needs game_systems rows for its slugs — run bgg:seed-top500 / the TTRPG seeder first. Missing board slugs: %s. Missing ttrpg slugs: %s',
                $resolvedBoard,
                $resolvedTtrpg,
                implode(', ', $missingBoard !== [] ? $missingBoard : ['none']),
                implode(', ', $missingTtrpg !== [] ? $missingTtrpg : ['none']),
            ));

            return false;
        }

        return true;
    }

    /**
     * Insert multiple rows (or track them in dry-run mode).
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function dryInsertMany(string $table, array $rows): void
    {
        // S06: the legacy games.game_system_id / campaigns.game_system_id anchor
        // columns were dropped. Raw batch rows still carry those keys, so
        // intercept games/campaigns here: harvest each row's system id into an
        // in-memory pivot accumulator (flushed by syncGameSystemPivots()) and
        // strip the dead key so the INSERT doesn't reference a column that no
        // longer exists.
        if ($table === 'games' || $table === 'campaigns') {
            $cleaned = [];
            foreach ($rows as $row) {
                $systemId = $row['game_system_id'] ?? null;
                $entityId = $row['id'] ?? null;
                if (is_string($systemId) && is_string($entityId)) {
                    if ($table === 'games') {
                        $this->pendingGameSystemPivots[] = [
                            'game_id' => $entityId,
                            'game_system_id' => $systemId,
                        ];
                    } else {
                        $this->pendingCampaignSystemPivots[] = [
                            'campaign_id' => $entityId,
                            'game_system_id' => $systemId,
                        ];
                    }
                }
                unset($row['game_system_id']);
                if ($table === 'games') {
                    // Attendance resolution only exists on completed,
                    // non-canceled batches (M069/S05/T5). Normalize the key
                    // set so one bulk INSERT never mixes row shapes —
                    // Postgres requires equal-length VALUES lists, and the
                    // campaign seeder batches completed and scheduled
                    // sessions together.
                    $row['attendance_resolved_at'] ??= null;
                    $row['attendance_resolution_method'] ??= null;
                }
                $cleaned[] = $row;
            }
            $rows = $cleaned;
        }

        if ($this->dryRun) {
            $this->dryCounts[$table] = ($this->dryCounts[$table] ?? 0) + count($rows);

            return;
        }

        // In bounded batches: a statement binds at most 65,535 parameters
        // (the driver's limit), and at the full scale of 10,000 users the
        // campaign blocks gather thousands of rows before they insert.
        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            DB::table($table)->insert($batch);
        }
    }

    /**
     * Flush the in-memory game_game_system / campaign_game_system pivot pairs
     * harvested by dryInsertMany() while it stripped the dropped anchor column
     * from games/campaigns batch rows.
     *
     * Replaces the former read-back from games.game_system_id / game_systems /
     * campaigns.game_system_id (those columns were retired in S06/T06).
     * insertOrIgnore keeps this idempotent against the migration's own backfill
     * and any prior seed run. Skipped in dry-run (no rows were written).
     */
    private function syncGameSystemPivots(): void
    {
        if ($this->dryRun) {
            return;
        }

        foreach (array_chunk($this->pendingGameSystemPivots, 500) as $chunk) {
            DB::table('game_game_system')->insertOrIgnore($chunk);
        }

        foreach (array_chunk($this->pendingCampaignSystemPivots, 500) as $chunk) {
            DB::table('campaign_game_system')->insertOrIgnore($chunk);
        }
    }

    /**
     * Generate a row ID for tables with bigint auto-increment PKs.
     * Queries the current max on first call per table, then increments.
     *
     * @var array<string, int>
     */
    private array $rowIdCounters = [];

    private function nextRowId(string $table): int
    {
        if (! isset($this->rowIdCounters[$table])) {
            $max = DB::table($table)->max('id') ?? 0;
            $this->rowIdCounters[$table] = is_numeric($max) ? (int) $max : 0;
        }

        return ++$this->rowIdCounters[$table];
    }

    // =========================================================================
    // HUBS AND PLACES
    // =========================================================================

    /**
     * Resolve the three demo hubs, curate the ones nobody has touched, and
     * teach the registry their names in other languages.
     *
     * A hub is public only once a place is linked to it (CityDirectoryService
     * ::resolveCity), so the hubs come first: every venue created afterwards
     * is linked to its city's hub. Curation is applied to a discovered hub
     * only — one an admin has already curated keeps their text.
     */
    private function prepareHomeHubs(): void
    {
        if ($this->dryRun) {
            return;
        }

        $curated = 0;
        foreach (array_keys(self::HOME_HUBS) as $city) {
            $hub = $this->homeHub($city);

            // A just-created row carries no state on the model yet (the default lives in the database).
            if (blank($hub->curation_state) || $hub->curation_state === 'discovered') {
                $curation = self::HUB_CURATION[$city];

                // The state is set here, not left to the City::saving hook: the
                // hook promotes a row that carries "discovered", and a hub this
                // process has just created does not carry it yet.
                $hub->fill([
                    'curation_state' => 'curated',
                    'intro' => $curation['intro'],
                    'featured' => $curation['featured'],
                    'hidden' => false,
                ])->save();
                $curated++;
            }

            // D390: a hub's names in other languages are learned as aliases,
            // so the other spelling finds the hub without a request.
            $names = array_values(array_filter(
                $hub->getTranslations('display_name'),
                fn ($name): bool => is_string($name) && $name !== '' && $name !== $hub->city,
            ));

            if ($names !== []) {
                app(CityAliasService::class)->learn($hub, $names, CityAliasService::SOURCE_CANONICAL);
            }
        }

        $this->info('Curated '.$curated.' hub(s); all '.count(self::HOME_HUBS).' demo hubs are in place.');
    }

    /**
     * The curated demo venues (VENUES), each complete and linked to its hub.
     *
     * CityRegistryService::linkToCity() is deliberately not used: it resolves
     * a place through its cell, and an unknown cell costs a Nominatim
     * request — a thousand of them on a fresh demo database. The catalogue
     * already states each place's city, so the link is written directly and
     * rememberHomeCells() hands the registry every demo cell up front.
     */
    /**
     * One text of a venue's operational notes from the catalogue (VENUES), or null when the venue has none.
     *
     * @param  array<string, string>  $meta
     */
    private function catalogueText(array $meta, string $key): ?string
    {
        $value = $meta[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function createLocations(): void
    {
        $this->newLine();
        $this->info('Creating the demo venues...');
        $total = array_sum(array_map('count', self::VENUES));
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach (self::VENUES as $city => $venues) {
            $this->locationsByCity[$city] = [];
            $hubId = $this->homeHub($city)->getKey();

            foreach ($venues as $venue) {
                $locId = (string) Str::uuid7();
                $meta = $venue['meta'] ?? [];
                $metadata = array_filter([
                    'fee_display' => $this->catalogueText($meta, 'fee'),
                    'house_rules' => $this->catalogueText($meta, 'rules'),
                    'overlap_guidance' => $this->catalogueText($meta, 'overlap'),
                ], fn (?string $value): bool => $value !== null);

                if ($this->dryRun) {
                    $this->dryCounts['locations'] = ($this->dryCounts['locations'] ?? 0) + 1;
                } else {
                    $location = new Location([
                        'id' => $locId,
                        'name' => $venue['name'].' '.self::MARKER,
                        'description' => $venue['desc'].' '.self::MARKER,
                        'address' => $venue['address'],
                        'city' => $city,
                        'postal_code' => $venue['plz'],
                        'country' => 'DEU',
                        'latitude' => $venue['lat'],
                        'longitude' => $venue['lng'],
                        'source' => 'demo-seed',
                        'is_verified' => true,
                        'venue_type' => VenueType::from($venue['type']),
                        ...(isset($venue['website']) ? ['website_url' => $venue['website']] : []),
                        ...($metadata !== [] ? ['venue_metadata' => $metadata] : []),
                    ]);

                    // city_id is not mass-assignable; the link is the seeder's own here.
                    $location->forceFill(['city_id' => $hubId]);
                    $location->save();
                }

                $this->locationsByCity[$city][] = $locId;
                $this->venueIdsByName[$city][$venue['name']] = $locId;

                if (isset($venue['managed'])) {
                    $this->managedVenueIds[$city][] = $locId;
                }

                $bar->advance();
            }
        }

        $bar->finish();
        $this->newLine();
        $this->info("Created {$total} venues across ".count($this->locationsByCity).' cities, each linked to its hub.');
    }

    /**
     * Hand the registry every demo cell — those of the venues and of the
     * districts — so nothing in the demo ever needs the geocoder: a device
     * fix in a demo district, a place, a typed area, all resolve from the
     * cell cache.
     */
    private function rememberHomeCells(): void
    {
        if ($this->dryRun) {
            return;
        }

        $cells = [];

        foreach (array_keys(self::HOME_HUBS) as $city) {
            $hubId = $this->homeHub($city)->getKey();

            if ($hubId === null) {
                continue;
            }

            foreach (self::VENUES[$city] as $venue) {
                $cells[Geohash::tilePrefix($venue['lat'], $venue['lng'], 5)] = $hubId;
            }

            foreach (self::DISTRICTS[$city] as [$name, $lat, $lng]) {
                $cells[Geohash::tilePrefix($lat, $lng, 5)] = $hubId;
            }
        }

        $now = now();
        $rows = [];

        foreach ($cells as $cell => $hubId) {
            $rows[] = ['geohash' => $cell, 'city_id' => $hubId, 'created_at' => $now];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('city_cells')->insertOrIgnore($chunk);
        }

        $this->info('Taught the registry '.count($rows).' demo cells.');
    }

    /**
     * The districts a demo member of a city may live in, one per geohash-5
     * cell — the platform records a cell's district once, at its centre, so
     * two districts sharing a cell would never both be stored.
     *
     * @return list<array{name: string, cell: string}>
     */
    private function cityDistricts(string $city): array
    {
        if (! isset($this->districtsByCity[$city])) {
            $seen = [];
            $districts = [];

            foreach (self::DISTRICTS[$city] as [$name, $lat, $lng]) {
                $cell = Geohash::tilePrefix($lat, $lng, 5);

                if (isset($seen[$cell])) {
                    continue;
                }

                $seen[$cell] = true;
                $districts[] = ['name' => $name, 'cell' => $cell];
            }

            $this->districtsByCity[$city] = $districts;
        }

        return $this->districtsByCity[$city];
    }

    /**
     * Hand the venues marked `managed` in the catalogue to a demo organizer
     * of their city: a managed venue shows its manager on the public page
     * and is the one kind of place a claim would make a member.
     */
    private function assignVenueManagers(): void
    {
        if ($this->dryRun || $this->managedVenueIds === []) {
            return;
        }

        $organizersByCity = [];
        foreach ($this->gmInfo as $gm) {
            $organizersByCity[$gm['city']][] = $gm['id'];
        }

        $assigned = 0;
        foreach ($this->managedVenueIds as $city => $venueIds) {
            $organizers = $organizersByCity[$city] ?? [];

            foreach ($venueIds as $venueId) {
                if ($organizers === []) {
                    break;
                }

                DB::table('locations')->where('id', $venueId)->update(['managed_by' => $organizers[array_rand($organizers)]]);
                $assigned++;
            }
        }

        $this->info("Gave {$assigned} venues a manager from the demo organizers.");
    }

    // =========================================================================
    // USERS
    // =========================================================================

    private function createUsers(): void
    {
        $this->info("Creating {$this->totalUsers} users...");

        $cityCounts = [
            'Berlin' => (int) round($this->totalUsers * 0.60),
            'Hamburg' => (int) round($this->totalUsers * 0.20),
            'München' => $this->totalUsers - (int) round($this->totalUsers * 0.60) - (int) round($this->totalUsers * 0.20),
        ];

        $password = Hash::make(self::PASSWORD);
        $bar = $this->output->createProgressBar($this->totalUsers);
        $bar->setRedrawFrequency(200);
        $bar->start();

        $usedEmails = [];
        $batch = [];

        foreach ($cityCounts as $city => $count) {
            $locs = $this->locationsByCity[$city] ?? [];
            if ($locs === []) {
                continue;
            }

            for ($i = 0; $i < $count; $i++) {
                // Pick gender then matching first name for realistic profiles
                $genderRoll = mt_rand() / mt_getrandmax();
                $gender = $genderRoll < 0.45 ? 'female' : ($genderRoll < 0.90 ? 'male' : 'other');
                $genderConsent = true;
                // Align pronouns with gender (with ~10% variation for realism)
                $pronounRoll = mt_rand() / mt_getrandmax();
                $userPronouns = $gender === 'female' ? ($pronounRoll < 0.90 ? 'she/her' : 'they/them')
                    : ($gender === 'male' ? ($pronounRoll < 0.90 ? 'he/him' : 'they/them')
                    : 'they/them');
                $firstNamePool = $gender === 'female' ? self::FIRST_FEMALE
                    : ($gender === 'male' ? self::FIRST_MALE : array_merge(self::FIRST_FEMALE, self::FIRST_MALE));
                $first = $firstNamePool[array_rand($firstNamePool)];
                $last = self::LAST_NAMES[array_rand(self::LAST_NAMES)];
                $districts = $this->cityDistricts($city);
                // About four in ten members have refined their area to a neighborhood.
                $district = mt_rand() / mt_getrandmax() < 0.40 ? $districts[array_rand($districts)] : null;

                $suffix = random_int(1000, 9999);

                $email = Str::slug("{$first}.{$last}.{$suffix}").'@example.org';
                while (isset($usedEmails[$email])) {
                    $suffix = random_int(1000, 9999);
                    $email = Str::slug("{$first}.{$last}.{$suffix}").'@example.org';
                }
                $usedEmails[$email] = true;

                $batch[] = [
                    'id' => $uid = (string) Str::uuid7(),
                    'name' => "{$first} {$last}",
                    'email' => $email,
                    'password' => $password,
                    'slug' => Str::slug("{$first}-{$last}").'-'.Str::random(6),
                    'email_verified_at' => now(),
                    'bio' => $this->playerBio($city).' '.self::MARKER,
                    'pronouns' => $userPronouns,
                    ...$this->homeAreaColumns($city, $district),
                    'preferred_language' => mt_rand(0, 1) === 1 ? 'de' : 'en',
                    'profile_complete' => true,
                    'profile_version' => 1,
                    'profile_updated_at' => now(),
                    'privacy_settings' => json_encode($this->randomPrivacySettings()),
                    'gender' => $gender,
                    'gender_consent' => $genderConsent,
                    'terms_accepted_at' => now(),
                    'privacy_policy_accepted_at' => now(),
                    'created_at' => now()->subDays(random_int(1, 180)),
                    'updated_at' => now(),
                ];
                $this->userCityMap[$uid] = $city;
                $this->userEmailMap[$uid] = $email;
                $this->userNameMap[$uid] = "{$first} {$last}";

                if (count($batch) >= 500) {
                    $this->dryInsertMany('users', $batch);
                    foreach ($batch as $row) {
                        $this->allUserIds[] = $row['id'];
                    }
                    $batch = [];
                    $bar->setProgress(count($this->allUserIds));
                }
            }
        }

        if ($batch !== []) {
            $this->dryInsertMany('users', $batch);
            foreach ($batch as $row) {
                $this->allUserIds[] = $row['id'];
            }
        }

        $bar->finish();
        $this->newLine();
        $this->info('Created '.count($this->allUserIds).' users.');
    }

    // =========================================================================
    // GM SETUP
    // =========================================================================

    private function setupGMs(): void
    {
        $this->newLine();
        $this->info("Setting up {$this->totalGms} game organizers...");

        $shuffled = $this->allUserIds;
        shuffle($shuffled);
        $gmUserIds = array_slice($shuffled, 0, $this->totalGms);
        $this->playerIds = array_values(array_diff($this->allUserIds, $gmUserIds));

        // Spatie role assignment (batch). The application creates the role
        // the first time it makes a game master (GmRoleService::assignGMRole),
        // so a fresh database does not have it yet: without this every demo
        // game master would hold a profile and a membership but not the role,
        // and the game-master features would be off for all of them. A dry run
        // never creates it. (The name is GmRoleService::ROLE_NAME, which is
        // private there.)
        $roleAttributes = ['name' => 'Game Master', 'guard_name' => 'web', 'team_id' => null];
        $role = Role::where($roleAttributes)->first()
            ?? ($this->dryRun ? null : Role::firstOrCreate($roleAttributes));
        if ($role !== null) {
            $rows = array_map(fn ($uid) => [
                'role_id' => $role->id,
                'model_type' => (new User)->getMorphClass(),
                'model_id' => $uid,
            ], $gmUserIds);
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->dryInsertMany('model_has_roles', $chunk);
            }
        }

        // Grant can_create_public_entries for all GMs
        $gmCount = count($gmUserIds);
        if ($this->dryRun) {
            $this->info("Would set can_create_public_entries=true on {$gmCount} GM users.");
        } else {
            User::whereIn('id', $gmUserIds)->update(['can_create_public_entries' => true]);
            $this->info("Set can_create_public_entries=true on {$gmCount} GM users.");
        }

        // GM profiles — batch insert for performance
        $proficiencies = GmProficiency::values();
        $bar = $this->output->createProgressBar(count($gmUserIds));
        $bar->setRedrawFrequency(200);
        $bar->start();

        $gmProfileBatch = [];
        foreach ($gmUserIds as $uid) {
            $city = $this->cityForUser($uid);
            $userName = $this->userNameMap[$uid] ?? 'gm';

            $profileId = (string) Str::uuid7();
            $specCount = random_int(1, 3);
            $specKeys = $this->randomKeys($proficiencies, min($specCount, count($proficiencies)));
            $specs = array_values(array_intersect_key(
                $proficiencies,
                array_flip($specKeys)
            ));

            $gmProfileBatch[] = [
                'id' => $profileId,
                'user_id' => $uid,
                'bio' => self::GM_BIOS[array_rand(self::GM_BIOS)].' '.self::MARKER,
                'specializations' => json_encode($specs),
                'slug' => Str::slug($userName).'-'.Str::random(6),
                'average_rating' => null,
                'review_count' => 0,
                'is_active' => mt_rand() / mt_getrandmax() < 0.90, // 90% active, 10% paused
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $this->gmProfileIds[$uid] = $profileId;
            $this->gmInfo[] = ['id' => $uid, 'city' => $city];
            $this->gmFollowers[$uid] = []; // initialize

            if (count($gmProfileBatch) >= 500) {
                $this->dryInsertMany('gm_profiles', $gmProfileBatch);
                $gmProfileBatch = [];
            }
            $bar->advance();
        }
        if ($gmProfileBatch !== []) {
            $this->dryInsertMany('gm_profiles', $gmProfileBatch);
        }
        $bar->finish();
        $this->newLine();

        // Memberships come before any game or campaign: a game master's
        // first game must not predate the membership that allows it.
        $this->createGmMemberships($gmUserIds);

        $this->info('GMs: '.count($this->gmInfo).' set up with profiles.');
    }

    private function cityForUser(string $userId): string
    {
        // Use prebuilt map (works in both dry-run and real mode)
        if (isset($this->userCityMap[$userId])) {
            return $this->userCityMap[$userId];
        }

        // Fallback: query DB (real mode only, for any user not in map)
        if (! $this->dryRun) {
            $user = User::find($userId);
            $hub = $user?->homeCity;
            if ($hub !== null) {
                $this->warn("cityForUser fallback hit for {$userId} — map may be incomplete.");

                return $this->userCityMap[$userId] = $hub->city;
            }
        }

        return 'Berlin';
    }

    /**
     * A demo member's home area: their city's hub, optionally refined to one
     * neighborhood, with the columns UserFactory::homeArea() derives — the
     * home-area factory state, written as part of the bulk row. A
     * neighborhood is the centre of its geohash-5 cell; its district is the
     * one the registry would return for that cell. HomeAreaService is not
     * called: it refreshes caches and queues a job per member, and this
     * seeder writes thousands of rows in batches.
     *
     * @param  array{name: string, cell: string}|null  $district
     * @return array{home_latitude: string|null, home_longitude: string|null, home_geohash_4: string|null, home_geohash_5: string|null, home_city_id: string|null, home_precision: string, home_district: string|null, home_source: string, home_set_at: Carbon}
     */
    private function homeAreaColumns(string $city, ?array $district = null): array
    {
        $columns = UserFactory::homeArea($this->homeHub($city), $district['cell'] ?? null);

        // A neighborhood is where the member's device put them; a hub alone
        // is what they declared.
        $columns['home_source'] = $district !== null ? 'browser' : 'declared';
        $columns['home_district'] = $district['name'] ?? null;

        return $columns;
    }

    /** A player's bio, in their own voice. */
    private function playerBio(string $city): string
    {
        return str_replace('{city}', $city, self::PLAYER_BIOS[array_rand(self::PLAYER_BIOS)]);
    }

    /**
     * The hub of a demo city: the registry row the environment already has
     * under the city's slug, else a canonical row the seeder creates — a
     * fresh demo database has no hubs, and a member's home area needs one.
     * In a dry run nothing is written: the hub is an unsaved model carrying
     * the centroid, which is all homeArea() reads.
     *
     * Hubs are registry rows and outlive demo:teardown, like the game
     * systems this seeder requires: the teardown removes the cohort, not the
     * places it names.
     */
    private function homeHub(string $city): City
    {
        if (isset($this->homeHubs[$city])) {
            return $this->homeHubs[$city];
        }

        $centre = self::HOME_HUBS[$city];
        $identity = [
            'city' => $city,
            'slug' => Str::slug($city),
            'osm_type' => 'R',
            'osm_id' => $centre['osm_id'],
            'osm_class' => 'boundary',
            'wikidata_id' => $centre['wikidata_id'],
            'latitude' => $centre['lat'],
            'longitude' => $centre['lng'],
            ...(isset($centre['names']) ? ['display_name' => $centre['names']] : []),
        ];

        $slug = $identity['slug'];

        // The row is found by its slug, or by the object itself: a registry
        // that already resolved this city under a suffixed slug holds the
        // same identity, and two rows for one object are what never may be.
        $existing = City::query()->where('slug', $slug)->first()
            ?? City::query()->where('osm_type', 'R')->where('osm_id', $centre['osm_id'])->first();

        return $this->homeHubs[$city] = $this->dryRun
            ? City::factory()->canonical($identity)->make()
            : ($existing ?? City::factory()->canonical($identity)->create());
    }

    // =========================================================================
    // SOCIAL GRAPH
    // =========================================================================

    private function buildSocialGraph(): void
    {
        $this->newLine();
        $this->info('Building social graph...');

        // Group players by city
        $playersByCity = [];
        foreach ($this->playerIds as $pid) {
            $playersByCity[$this->cityForUser($pid)][] = $pid;
        }

        /** @var list<array<string, mixed>> $insertRows */
        $insertRows = [];  // Batch accumulator
        $total = 0;
        $flushEvery = 200; // Flush every N rows to keep memory bounded

        $flush = function () use (&$insertRows, &$total): void {
            if ($insertRows === []) {
                return;
            }
            if ($this->dryRun) {
                $this->dryCounts['user_relationships'] = ($this->dryCounts['user_relationships'] ?? 0) + count($insertRows);
            } else {
                // Dedup at flush time by (user_id, related_user_id) to avoid unique violations
                $uniqueRows = [];
                foreach ($insertRows as $row) {
                    $uid = is_string($row['user_id'] ?? null) ? $row['user_id'] : '';
                    $rid = is_string($row['related_user_id'] ?? null) ? $row['related_user_id'] : '';
                    $key = $uid.':'.$rid;
                    $uniqueRows[$key] = $row;
                }
                // Chunk to stay under PostgreSQL's 65,535 parameter limit (6 params per row → max ~10,000 rows)
                foreach (array_chunk(array_values($uniqueRows), 5000) as $chunk) {
                    DB::table('user_relationships')->insertOrIgnore($chunk);
                }
            }
            $total += count($insertRows);
            $insertRows = [];
        };

        // --- City-level social clusters ---
        foreach ($playersByCity as $city => $cityPlayers) {
            $clusterSize = random_int(25, 70);
            $clusters = array_chunk($cityPlayers, $clusterSize);

            // Within-cluster mutual follows (30-50% density)
            foreach ($clusters as $cluster) {
                $density = random_int(30, 50) / 100;
                $n = count($cluster);
                for ($i = 0; $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        if (mt_rand() / mt_getrandmax() < $density) {
                            $this->addFollow($cluster[$i], $cluster[$j], $insertRows);
                            $this->addFollow($cluster[$j], $cluster[$i], $insertRows);
                        }
                    }
                }
                // Flush after each cluster to bound memory
                if (count($insertRows) >= $flushEvery) {
                    $flush();
                }
            }

            // Inter-cluster: each user follows ~0-5 random users from other clusters.
            // Pre-compute all city players once; pick and skip same-cluster hits.
            $allCityPlayers = $cityPlayers;

            foreach ($clusters as $cluster) {
                $clusterSet = array_flip($cluster); // O(1) membership test
                foreach ($cluster as $uid) {
                    $followCount = random_int(0, 5);
                    $attempts = 0;
                    for ($f = 0; $f < $followCount && $attempts < $followCount * 3; $attempts++) {
                        $target = $allCityPlayers[array_rand($allCityPlayers)];
                        if (isset($clusterSet[$target])) {
                            continue; // same cluster, try again
                        }
                        $this->addFollow($uid, $target, $insertRows);
                        $f++;
                    }
                }
            }
        }

        // --- GM followers: 30-200 players follow each GM in their city ---
        foreach ($this->gmInfo as $gm) {
            $cityPlayers = $playersByCity[$gm['city']] ?? [];
            $followerCount = min(random_int(30, 200), count($cityPlayers));
            $keys = $this->randomKeys($cityPlayers, $followerCount);
            foreach ($keys as $k) {
                $this->addFollow($cityPlayers[(int) $k], $gm['id'], $insertRows);
            }
            // Flush per GM to keep memory bounded
            if (count($insertRows) >= $flushEvery) {
                $flush();
            }
        }

        // --- Cross-city GM→GM follows (2%) ---
        // Pre-group by city to avoid O(n²) all-pairs iteration
        $gmByCity = [];
        foreach ($this->gmInfo as $gm) {
            $gmByCity[$gm['city']][] = $gm['id'];
        }
        $cities = array_keys($gmByCity);
        $cityCount = count($cities);
        for ($ci = 0; $ci < $cityCount; $ci++) {
            for ($cj = $ci + 1; $cj < $cityCount; $cj++) {
                $listA = $gmByCity[$cities[$ci]];
                $listB = $gmByCity[$cities[$cj]];
                foreach ($listA as $a) {
                    foreach ($listB as $b) {
                        if (mt_rand() / mt_getrandmax() < 0.02) {
                            $this->addFollow($a, $b, $insertRows);
                        }
                    }
                }
            }
        }

        $flush();
        $this->info("Created {$total} follow relationships.");
    }

    /**
     * Add a follow relationship. Batches into $insertRows.
     * Dedup is handled at flush time via insertOrIgnore.
     *
     * @param  array<int, array<string, mixed>>  $insertRows
     */
    private function addFollow(string $from, string $to, array &$insertRows): void
    {
        if ($from === $to) {
            return;
        }
        $insertRows[] = [
            'id' => (string) Str::uuid7(),
            'user_id' => $from,
            'related_user_id' => $to,
            'type' => RelationshipType::Follow->value,
            'created_at' => now()->subDays(random_int(1, 120)),
            'updated_at' => now(),
        ];

        // Build the gmFollowers index for later use
        if (isset($this->gmFollowers[$to])) {
            $this->gmFollowers[$to][] = $from;
        }
    }

    /**
     * Select participants respecting visibility rules:
     *  - Private: only followers of the GM, joined via invitation
     *  - Protected: mix of followers (via application) + random others
     *  - Public: anyone
     *
     * @return array<int, string>
     */
    private function selectParticipants(string $gmId, int $count, string $visibility): array
    {
        $followers = $this->gmFollowers[$gmId] ?? [];

        if ($visibility === Visibility::Private->value) {
            // Only followers, via friend_invite
            $take = min($count, count($followers));
            $keys = $this->randomKeys($followers, $take);

            return array_map(fn ($k) => $followers[$k], $keys);
        }

        if ($visibility === Visibility::Protected->value) {
            // 60% followers, rest from general pool
            $fromFollowers = (int) ceil($count * 0.6);
            $fTake = min($fromFollowers, count($followers));
            $fKeys = count($followers) > 0 ? $this->randomKeys($followers, $fTake) : [];
            $picked = array_map(fn ($k) => $followers[$k], $fKeys);
            $remaining = $count - count($picked);
            if ($remaining > 0) {
                $pool = array_values(array_diff($this->playerIds, $picked));
                $rKeys = $this->randomKeys($pool, min($remaining, count($pool)));
                $picked = array_merge($picked, array_map(fn ($k) => $pool[(int) $k], $rKeys));
            }

            return $picked;
        }

        // Public: random via randomKeys (O(k) instead of O(n) shuffle)
        $pool = $this->playerIds;
        $take = min($count, count($pool));
        $keys = $this->randomKeys($pool, $take);

        return array_map(fn ($k) => $pool[$k], $keys);
    }

    /**
     * Safe array_rand that always returns an array of keys, even when count is 1.
     * PHP's array_rand returns a single int when count=1, which breaks (array) casts.
     *
     * @param  array<mixed>  $arr
     * @return list<int|string>
     */
    private function randomKeys(array $arr, int $count): array
    {
        $count = min($count, count($arr));
        if ($count <= 0 || $arr === []) {
            return [];
        }

        /** @var non-empty-list<int|string> $keys */
        $keys = (array) array_rand($arr, $count);

        return $keys;
    }

    /**
     * Get invitee_email for a participant when the join source is invite-based.
     * Returns null for non-invite sources.
     */
    private function inviteeEmailForSource(string $userId, string $joinSource): ?string
    {
        return in_array($joinSource, ['friend_invite', 'email_invite'], true)
            ? ($this->userEmailMap[$userId] ?? null)
            : null;
    }

    private function joinSourceForVisibility(string $visibility, bool $allowShortLink = true): string
    {
        // CHECK constraints allow: friend_invite, share_link, application, email_invite, short_link
        // Mix join sources to exercise all discovery paths.
        if ($visibility === Visibility::Private->value) {
            $roll = mt_rand() / mt_getrandmax();
            if ($roll < 0.55) {
                return 'friend_invite';
            }
            if ($roll < 0.80) {
                return 'share_link';
            }

            return 'email_invite';
        }

        if ($visibility === Visibility::Protected->value) {
            $roll = mt_rand() / mt_getrandmax();
            if ($roll < 0.45) {
                return 'application';
            }
            if ($roll < 0.80) {
                return 'share_link';
            }

            return 'friend_invite';
        }

        // Public
        $roll = mt_rand() / mt_getrandmax();
        if ($roll < 0.55) {
            return 'application';
        }
        if ($roll < 0.85) {
            return 'share_link';
        }

        return $allowShortLink ? 'short_link' : 'share_link';
    }

    // =========================================================================
    // COMPLETED BOARD GAME SESSIONS
    // =========================================================================

    private function createCompletedBoardGameSessions(): void
    {
        $this->newLine();
        $this->info('Creating completed board game sessions...');
        if ($this->boardGamePool === []) {
            $this->warn('No board game systems in pool. Skipping.');

            return;
        }

        $bar = $this->output->createProgressBar(count($this->gmInfo));
        $bar->setRedrawFrequency(50);
        $bar->start();

        /** @var list<array<string, mixed>> $gameBatch */
        $gameBatch = [];
        /** @var list<array<string, mixed>> $participantBatch */
        $participantBatch = [];
        /** @var list<array<string, mixed>> $applicationBatch */
        $applicationBatch = [];

        foreach ($this->gmInfo as $gm) {
            $sessionCount = random_int(3, 12);
            $city = $gm['city'];
            $cityLocs = $this->locationsByCity[$city] ?? [];

            for ($s = 0; $s < $sessionCount; $s++) {
                $game = $this->boardGamePool[array_rand($this->boardGamePool)];

                $maxPlayers = random_int($game['min'], $game['max']);
                $minPlayers = max($game['min'], $maxPlayers - 2);
                $isBench = mt_rand() / mt_getrandmax() < 0.20;
                $locationId = $cityLocs[array_rand($cityLocs)] ?? null;

                // Visibility: 25% public, 35% protected, 40% private
                $roll = mt_rand() / mt_getrandmax();
                $visibility = $roll < 0.25 ? Visibility::Public
                    : ($roll < 0.60 ? Visibility::Protected : Visibility::Private);

                // Experience level: 40% all, 25% beginner, 20% intermediate, 15% advanced
                $expRoll = mt_rand() / mt_getrandmax();
                $experienceLevel = $expRoll < 0.40 ? ExperienceLevel::All
                    : ($expRoll < 0.65 ? ExperienceLevel::Beginner
                    : ($expRoll < 0.85 ? ExperienceLevel::Intermediate : ExperienceLevel::Advanced));

                $daysAgo = random_int(7, 180);
                // Evening wall time on the community clock (R089), stored as
                // a true UTC instant.
                $dateTime = Carbon::now(community_timezone())->subDays($daysAgo)->setTime(random_int(14, 20), random_int(0, 3) * 15)->setTimezone('UTC');

                $language = random_int(0, 2) > 0 ? 'de' : 'en'; // ~66% DE, ~33% EN
                $gameId = (string) Str::uuid7();
                $suffixes = self::SESSION_SUFFIXES[$language];
                $suffix = $suffixes[array_rand($suffixes)];
                $descs = self::BOARD_DESCRIPTIONS[$language];
                $recaps = self::RECAPS[$language];

                // ~5% of past sessions are cancelled (no recap, no attendance)
                $isCancelled = mt_rand() / mt_getrandmax() < 0.05;
                $gameStatus = $isCancelled
                    ? GameStatus::Canceled->value
                    : GameStatus::Completed->value;

                $gameBatch[] = [
                    'id' => $gameId,
                    'owner_id' => $gm['id'],
                    'campaign_id' => null,
                    'game_system_id' => $game['id'],
                    'name' => json_encode([$language => $game['name'].' '.$suffix.' '.self::MARKER]),
                    'description' => json_encode([$language => $descs[array_rand($descs)].' '.self::MARKER]),
                    'game_type' => GameType::BoardGame->value,
                    'date_time' => $dateTime,
                    'expected_duration' => round($game['dur'] / 60, 1), // minutes → hours
                    'location_id' => $locationId,
                    'location' => $this->buildLocationJson($locationId),
                    'status' => $gameStatus,
                    'visibility' => $visibility->value,
                    'experience_level' => $experienceLevel->value,
                    'min_players' => $minPlayers,
                    'max_players' => $maxPlayers,
                    'bench_mode' => $isBench,
                    'vibe_flags' => json_encode($this->randomVibes('board')),
                    'safety_rules' => json_encode([]),
                    'language' => $language,
                    'attendance_resolved_at' => $isCancelled ? null : $dateTime->copy()->addDay(),
                    'attendance_resolution_method' => $isCancelled ? null : 'manual',
                    'created_at' => $dateTime->copy()->subDays(random_int(3, 14)),
                    'updated_at' => $dateTime,
                ];

                // Select participants using visibility-aware logic
                $playerCount = random_int(max(1, $minPlayers - 1), max(1, $maxPlayers - 1));
                $selected = $this->selectParticipants($gm['id'], $playerCount, $visibility->value);
                $joinSource = $this->joinSourceForVisibility($visibility->value);

                $participantIds = [$gm['id']];

                // GM as owner
                $gmJoinedAt = $dateTime->copy()->subDays(random_int(1, 7));
                $participantBatch[] = [
                    'id' => (string) Str::uuid7(),
                    'game_id' => $gameId,
                    'user_id' => $gm['id'],
                    'role' => ParticipantRole::Owner->value,
                    'status' => ParticipantStatus::Approved->value,
                    'attendance_status' => $isCancelled ? null : AttendanceStatus::Attended->value,
                    'join_source' => 'application',
                    'invitee_email' => null,
                    'benched_at' => null,
                    'waitlisted_at' => null,
                    'created_at' => $gmJoinedAt,
                    // approved_at is stamped by GameParticipantObserver::saving()
                    // on real writes; raw DB inserts bypass the observer, so set
                    // it explicitly here: production stamps every Approved row,
                    // and the agreement lock (D314) reads approved_at.
                    'approved_at' => $gmJoinedAt,
                ];

                // Players — batch
                foreach ($selected as $pid) {
                    $attendance = $isCancelled ? null : (mt_rand() / mt_getrandmax() < 0.90
                        ? AttendanceStatus::Attended->value
                        : AttendanceStatus::NoShow->value);

                    $playerJoinedAt = $dateTime->copy()->subDays(random_int(1, 7));
                    $participantBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pid,
                        'role' => ParticipantRole::Player->value,
                        'status' => ParticipantStatus::Approved->value,
                        'attendance_status' => $attendance,
                        'join_source' => $joinSource,
                        'invitee_email' => $this->inviteeEmailForSource($pid, $joinSource),
                        'benched_at' => null,
                        'waitlisted_at' => null,
                        'created_at' => $playerJoinedAt,
                        'approved_at' => $playerJoinedAt,
                    ];
                    if (! $isCancelled && $attendance === AttendanceStatus::Attended->value) {
                        $participantIds[] = $pid;
                    }

                    $applicationBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pid,
                        'status' => ParticipantStatus::Approved->value,
                        'message' => null,
                        'created_at' => $dateTime->copy()->subDays(random_int(3, 14)),
                        'updated_at' => $dateTime->copy()->subDays(random_int(1, 7)),
                    ];
                }

                // Overflow
                $overflowCount = random_int(0, 4);
                $overflowPool = array_values(array_diff($this->playerIds, $selected, [$gm['id']]));
                $overflowKeys = $this->randomKeys($overflowPool, min($overflowCount, count($overflowPool)));
                $overflowPlayers = array_map(fn ($k) => $overflowPool[(int) $k], $overflowKeys);

                foreach ($overflowPlayers as $pid) {
                    $status = $isBench ? ParticipantStatus::Benched->value : ParticipantStatus::Waitlisted->value;

                    $participantBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pid,
                        'role' => ParticipantRole::Player->value,
                        'status' => $status,
                        'attendance_status' => null,
                        'join_source' => 'application',
                        'invitee_email' => null,
                        'benched_at' => $isBench ? $dateTime->copy()->subDays(random_int(0, 5)) : null,
                        'waitlisted_at' => $isBench ? null : $dateTime->copy()->subDays(random_int(0, 5)),
                        'created_at' => $dateTime->copy()->subDays(random_int(1, 7)),
                        // Key present (null) for batch-insert uniformity; only
                        // Approved participants carry a real approved_at value.
                        'approved_at' => null,
                    ];

                    // Application matching the overflow participant's status
                    $applicationBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pid,
                        'status' => $isBench ? 'rejected' : 'pending',
                        'message' => null,
                        'created_at' => $dateTime->copy()->subDays(random_int(3, 14)),
                        'updated_at' => $dateTime->copy()->subDays(random_int(1, 7)),
                    ];
                }

                // Flush batches when large enough — games must flush before
                // participants AND applications to satisfy FK constraints
                $needFlush = count($participantBatch) >= 500
                    || count($applicationBatch) >= 500
                    || count($gameBatch) >= 500;
                if ($needFlush) {
                    $this->dryInsertMany('games', $gameBatch);
                    $gameBatch = [];
                    $this->dryInsertMany('game_participants', $participantBatch);
                    $participantBatch = [];
                    if ($applicationBatch !== []) {
                        $this->dryInsertMany('game_applications', $applicationBatch);
                        $applicationBatch = [];
                    }
                }

                if (! $isCancelled) {
                    $this->completedGames[] = [
                        'game_id' => $gameId,
                        'owner_id' => $gm['id'],
                        'participant_ids' => $participantIds,
                        'language' => $language,
                        'is_session_zero' => false,
                        'campaign_id' => null,
                    ];

                    // Queue attendance reports: GM reports attendance for each attended player
                    foreach ($participantIds as $pid) {
                        if ($pid === $gm['id']) {
                            continue;
                        }
                        $this->attendanceReportQueue[] = [
                            'game_id' => $gameId,
                            'owner_id' => $gm['id'],
                            'reported_id' => $pid,
                            'attendance' => AttendanceStatus::Attended->value,
                        ];
                    }
                }
            }

            $bar->advance();
        }

        // Flush remaining batches
        if ($gameBatch !== []) {
            $this->dryInsertMany('games', $gameBatch);
        }
        if ($participantBatch !== []) {
            $this->dryInsertMany('game_participants', $participantBatch);
        }
        if ($applicationBatch !== []) {
            $this->dryInsertMany('game_applications', $applicationBatch);
        }

        $bar->finish();
        $this->newLine();
        $this->info('Created '.count($this->completedGames).' completed board game sessions.');
    }

    // =========================================================================
    // REVIEWS
    // =========================================================================

    private function createReviews(): void
    {
        $this->newLine();
        $this->info('Creating reviews...');
        $proficiencies = GmProficiency::values();
        $bar = $this->output->createProgressBar(count($this->completedGames));
        $bar->setRedrawFrequency(200);
        $bar->start();

        $total = 0;
        $batch = [];

        foreach ($this->completedGames as $game) {
            $gmProfileId = $this->gmProfileIds[$game['owner_id']] ?? null;
            if ($gmProfileId === null) {
                $bar->advance();

                continue;
            }

            $participants = array_values(array_filter(
                $game['participant_ids'],
                fn ($pid) => $pid !== $game['owner_id']
            ));

            if ($participants === []) {
                $bar->advance();

                continue;
            }

            $reviewRate = random_int(60, 80) / 100;
            $reviewerCount = max(1, (int) (count($participants) * $reviewRate));
            $reviewerKeys = $this->randomKeys($participants, min($reviewerCount, count($participants)));

            $isSessionZero = $game['is_session_zero'] === true;
            $reviewBodies = $isSessionZero
                ? self::SESSION_ZERO_REVIEW_BODIES[$game['language']]
                : self::REVIEW_BODIES[$game['language']];

            foreach ($reviewerKeys as $k) {
                // Distribution: 27%→5★, 36%→4★, 20%→3★, 17%→2★ (range 2-5 per spec)
                $roll = mt_rand() / mt_getrandmax();
                $rating = $roll < 0.27 ? 5 : ($roll < 0.63 ? 4 : ($roll < 0.83 ? 3 : 2));

                $tagKeys = $this->randomKeys($proficiencies, min(random_int(1, 3), count($proficiencies)));
                $tags = array_values(array_intersect_key(
                    $proficiencies,
                    array_flip($tagKeys)
                ));

                $batch[] = [
                    'id' => (string) Str::uuid7(),
                    'reviewable_type' => (new Game)->getMorphClass(),
                    'reviewable_id' => $game['game_id'],
                    'reviewer_id' => $participants[(int) $k],
                    'gm_profile_id' => $gmProfileId,
                    'rating' => $rating,
                    'body' => $reviewBodies[array_rand($reviewBodies)].' '.self::MARKER,
                    'proficiency_tags' => json_encode($tags),
                    'status' => 'published',
                    'reported_at' => null,
                    'reported_by' => null,
                    'reply' => null,
                    'replied_at' => null,
                    'created_at' => now()->subDays(random_int(1, 30)),
                    'updated_at' => now(),
                ];
                $total++;

                if (count($batch) >= 500) {
                    $this->dryInsertMany('reviews', $batch);
                    $batch = [];
                }
            }

            $bar->advance();
        }

        if ($batch !== []) {
            $this->dryInsertMany('reviews', $batch);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Created {$total} reviews.");
    }

    // =========================================================================
    // CAMPAIGN REVIEWS
    // =========================================================================

    private function createCampaignReviews(): void
    {
        if ($this->completedCampaignsForReview === []) {
            return;
        }

        $this->newLine();
        $this->info('Creating campaign reviews...');
        $proficiencies = GmProficiency::values();

        $bar = $this->output->createProgressBar(count($this->completedCampaignsForReview));
        $bar->setRedrawFrequency(200);
        $bar->start();

        $total = 0;
        $batch = [];

        foreach ($this->completedCampaignsForReview as $campaign) {
            $gmProfileId = $this->gmProfileIds[$campaign['owner_id']] ?? null;
            if ($gmProfileId === null) {
                $bar->advance();

                continue;
            }

            $participants = $campaign['participant_ids'];
            if ($participants === []) {
                $bar->advance();

                continue;
            }

            // ~50-70% of eligible participants write campaign-level reviews
            $reviewRate = random_int(50, 70) / 100;
            $reviewerCount = max(1, (int) (count($participants) * $reviewRate));
            $reviewerKeys = $this->randomKeys($participants, min($reviewerCount, count($participants)));

            $language = $campaign['language']; // shape always has language
            $reviewBodies = $language === 'de'
                ? [
                    'Tolle Kampagne mit gutem Storyverlauf. '.self::MARKER,
                    'Sehr empfehlenswert! Wir hatten viel Spaß. '.self::MARKER,
                    'Gute Balance zwischen Story und Kampf. '.self::MARKER,
                    'Spannende Kampagne mit interessanten Charakteren. '.self::MARKER,
                    'Kampagne war gut strukturiert und hat Spaß gemacht. '.self::MARKER,
                    'Leider etwas zu lang, aber sonst gut. '.self::MARKER,
                    'Mittelmäßig, hatte mir mehr erhofft. '.self::MARKER,
                    'Nicht meins, aber fair geleitet. '.self::MARKER,
                ]
                : [
                    'Great campaign with a well-structured story arc. '.self::MARKER,
                    'Highly recommended! We had a blast throughout. '.self::MARKER,
                    'Good balance between roleplay and combat encounters. '.self::MARKER,
                    'Engaging campaign with memorable NPCs and plot twists. '.self::MARKER,
                    'Campaign was well-paced and kept everyone engaged. '.self::MARKER,
                    'A bit slow in the middle, but strong finish. '.self::MARKER,
                    'Decent but didn\'t quite live up to the premise. '.self::MARKER,
                    'Not my style, but the GM was fair and prepared. '.self::MARKER,
                ];

            foreach ($reviewerKeys as $k) {
                // Distribution: 27%→5★, 36%→4★, 20%→3★, 17%→2★ (range 2-5 per spec)
                $roll = mt_rand() / mt_getrandmax();
                $rating = $roll < 0.27 ? 5 : ($roll < 0.63 ? 4 : ($roll < 0.83 ? 3 : 2));

                $tagKeys = $this->randomKeys($proficiencies, min(random_int(1, 3), count($proficiencies)));
                $tags = array_values(array_intersect_key(
                    $proficiencies,
                    array_flip($tagKeys)
                ));

                $batch[] = [
                    'id' => (string) Str::uuid7(),
                    'reviewable_type' => (new Campaign)->getMorphClass(),
                    'reviewable_id' => $campaign['campaign_id'],
                    'reviewer_id' => $participants[$k],
                    'gm_profile_id' => $gmProfileId,
                    'rating' => $rating,
                    'body' => $reviewBodies[array_rand($reviewBodies)],
                    'proficiency_tags' => json_encode($tags),
                    'status' => 'published',
                    'reported_at' => null,
                    'reported_by' => null,
                    'reply' => null,
                    'replied_at' => null,
                    'created_at' => now()->subDays(random_int(1, 30)),
                    'updated_at' => now(),
                ];
                $total++;

                if (count($batch) >= 500) {
                    $this->dryInsertMany('reviews', $batch);
                    $batch = [];
                }
            }

            $bar->advance();
        }

        if ($batch !== []) {
            $this->dryInsertMany('reviews', $batch);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Created {$total} campaign reviews.");
    }

    // =========================================================================
    // CAMPAIGNS + SESSIONS
    // =========================================================================

    private function createCampaigns(): void
    {
        $this->newLine();
        $this->info('Creating campaigns...');
        if ($this->ttrpgPool === [] && $this->boardGamePool === []) {
            $this->warn('No TTRPG or board game systems in pool. Skipping campaigns.');

            return;
        }

        // Pre-compute static arrays used in tight loops (avoids per-iteration collect() allocations).
        // Cadence values only — deliberately excludes 'custom' so demo campaigns
        // exercise the plan-ahead nudge paths (irregular campaigns never nudge).
        $recurrenceOptions = ['weekly', 'bi-weekly', 'monthly'];
        $experienceLevels = array_map(fn ($case) => $case->value, ExperienceLevel::cases());

        $bar = $this->output->createProgressBar(count($this->gmInfo));
        $bar->setRedrawFrequency(50);
        $bar->start();

        $totalCampaigns = 0;
        $totalSessions = 0;
        $totalGatherings = 0;

        // Batch accumulators — flush every 500 rows for performance
        /** @var list<array<string, mixed>> $campaignBatch */
        $campaignBatch = [];
        /** @var list<array<string, mixed>> $campaignParticipantBatch */
        $campaignParticipantBatch = [];
        /** @var list<array<string, mixed>> $campaignApplicationBatch */
        $campaignApplicationBatch = [];
        /** @var list<array<string, mixed>> $gameBatch */
        $gameBatch = [];
        /** @var list<array<string, mixed>> $gameParticipantBatch */
        $gameParticipantBatch = [];
        /** @var list<array<string, mixed>> $gameApplicationBatch */
        $gameApplicationBatch = [];

        $flushAll = function () use (
            &$campaignBatch, &$campaignParticipantBatch, &$campaignApplicationBatch,
            &$gameBatch, &$gameParticipantBatch, &$gameApplicationBatch,
        ): void {
            if ($campaignBatch !== []) {
                $this->dryInsertMany('campaigns', $campaignBatch);
                $campaignBatch = [];
            }
            if ($campaignParticipantBatch !== []) {
                $this->dryInsertMany('campaign_participants', $campaignParticipantBatch);
                $campaignParticipantBatch = [];
            }
            if ($campaignApplicationBatch !== []) {
                $this->dryInsertMany('campaign_applications', $campaignApplicationBatch);
                $campaignApplicationBatch = [];
            }
            if ($gameBatch !== []) {
                $this->dryInsertMany('games', $gameBatch);
                $gameBatch = [];
            }
            if ($gameParticipantBatch !== []) {
                $this->dryInsertMany('game_participants', $gameParticipantBatch);
                $gameParticipantBatch = [];
            }
            if ($gameApplicationBatch !== []) {
                $this->dryInsertMany('game_applications', $gameApplicationBatch);
                $gameApplicationBatch = [];
            }
        };

        foreach ($this->gmInfo as $gm) {
            $campaignCount = random_int(1, 4);
            $city = $gm['city'];
            $cityLocs = $this->locationsByCity[$city] ?? [];

            for ($c = 0; $c < $campaignCount; $c++) {
                // ── Campaign type: ~20% Gathering (multi-system board game
                // night) when board systems are available, else TTRPG. ──
                $isGathering = $this->boardGamePool !== [] && mt_rand() / mt_getrandmax() < 0.20;
                $gameType = $isGathering ? GameType::Gathering : GameType::Ttrpg;

                if ($isGathering) {
                    // Pick 2-6 distinct board game systems (the multi-system
                    // offering that distinguishes a Gathering from a single-
                    // system board session). Dedup by id — the weighted pool
                    // can contain the same system multiple times.
                    $want = random_int(2, max(2, min(6, count($this->boardGamePool))));
                    $shuffled = $this->boardGamePool;
                    shuffle($shuffled);
                    $systemIds = [];
                    foreach ($shuffled as $candidate) {
                        if (! in_array($candidate['id'], $systemIds, true)) {
                            $systemIds[] = $candidate['id'];
                        }
                        if (count($systemIds) >= $want) {
                            break;
                        }
                    }
                    $representativeSystemId = $systemIds[0];
                    // Gatherings are larger, casual tables — no bench mode.
                    $maxPlayers = random_int(8, 12);
                    $minPlayers = max(3, $maxPlayers - 4);
                    $isBench = false;
                    $vibeType = 'board';
                    $safetyTools = ['lines_and_veils', 'x-card'];
                } else {
                    $rpg = $this->ttrpgPool[array_rand($this->ttrpgPool)];
                    $maxPlayers = random_int($rpg['min'], $rpg['max']);
                    $minPlayers = max($rpg['min'], $maxPlayers - 2);
                    $isBench = mt_rand() / mt_getrandmax() < 0.20;
                    $systemIds = [$rpg['id']];
                    $representativeSystemId = $rpg['id'];
                    $vibeType = 'ttrpg';
                    $safetyTools = ['session_zero', 'lines_and_veils', 'x-card'];
                }

                // ── Campaign settings every session must honor: recurrence
                // cadence, time-of-day, and session duration. Previously the
                // seeder generated random per-session times/durations that
                // contradicted these, making the campaign detail page look
                // incoherent (a weekly-18:00 campaign with sessions at random
                // times, random durations, wrong spacing). ──
                $recurrence = $recurrenceOptions[array_rand($recurrenceOptions)];
                $cadenceDays = match ($recurrence) {
                    'weekly' => 7,
                    'bi-weekly' => 14,
                    'monthly' => 30,
                };
                $timeHour = random_int(14, 20);
                $timeMinute = random_int(0, 3) * 15;
                $timeOfDay = sprintf('%02d:%02d', $timeHour, $timeMinute);
                $sessionDuration = $isGathering
                    ? (float) random_int(2, 4) + (mt_rand() / mt_getrandmax() < 0.5 ? 0.0 : 0.5)
                    : (float) random_int(3, 5);

                $locationId = $cityLocs[array_rand($cityLocs)] ?? null;

                // Visibility: 20% public, 40% protected, 40% private
                $roll = mt_rand() / mt_getrandmax();
                $visibility = $roll < 0.20 ? Visibility::Public
                    : ($roll < 0.60 ? Visibility::Protected : Visibility::Private);

                // ~25% of campaigns are completed, ~10% cancelled, rest active
                $statusRoll = mt_rand() / mt_getrandmax();
                $campaignStatus = $statusRoll < 0.65 ? 'active' : ($statusRoll < 0.75 ? 'cancelled' : 'completed');

                $campaignId = (string) Str::uuid7();
                $language = random_int(0, 2) > 0 ? 'de' : 'en'; // ~66% DE
                $campaignNames = self::CAMPAIGN_NAMES[$language];
                $campaignDescs = self::CAMPAIGN_DESCRIPTIONS[$language];
                $campaignName = $campaignNames[array_rand($campaignNames)];
                $campaignCreatedAt = now()->subDays(random_int(14, 60));
                $campaignExpLevel = $experienceLevels[array_rand($experienceLevels)];
                $hostNote = $isGathering ? self::GATHERING_HOST_NOTES[$language][array_rand(self::GATHERING_HOST_NOTES[$language])] : null;

                $campaignBatch[] = [
                    'id' => $campaignId,
                    'owner_id' => $gm['id'],
                    'game_system_id' => $representativeSystemId,
                    'game_type' => $gameType->value,
                    'location_id' => $locationId,
                    'name' => json_encode([$language => $campaignName.' '.self::MARKER]),
                    'description' => json_encode([$language => $campaignDescs[array_rand($campaignDescs)].' '.self::MARKER]),
                    'visibility' => $visibility->value,
                    'min_players' => $minPlayers,
                    'max_players' => $maxPlayers,
                    'recurrence' => $recurrence,
                    'time_of_day' => $timeOfDay,
                    'session_duration' => $sessionDuration,
                    'experience_level' => $campaignExpLevel,
                    'vibe_flags' => json_encode($this->randomVibes($vibeType)),
                    'safety_rules' => json_encode(['tools' => $safetyTools]),
                    'bench_mode' => $isBench,
                    'status' => $campaignStatus,
                    'language' => $language,
                    'created_at' => $campaignCreatedAt,
                    'updated_at' => now(),
                ];

                // Queue the extra (non-representative) system pivots for multi-
                // system gatherings. dryInsertMany()'s harvest attaches the
                // representative (game_system_id) to the pivot; these are the
                // additional 1-5 systems. insertOrIgnore in syncGameSystemPivots
                // keeps this idempotent.
                foreach (array_slice($systemIds, 1) as $extraSid) {
                    $this->pendingCampaignSystemPivots[] = [
                        'campaign_id' => $campaignId,
                        'game_system_id' => $extraSid,
                    ];
                }

                if ($isGathering) {
                    $totalGatherings++;
                }

                // Select campaign participants using same visibility-aware logic
                $playerCount = random_int(max(2, $minPlayers - 1), max(2, $maxPlayers - 1));
                $selected = $this->selectParticipants($gm['id'], $playerCount, $visibility->value);
                $joinSource = $this->joinSourceForVisibility($visibility->value, false);
                $campaignParticipants = array_merge([$gm['id']], $selected);

                // Owner participant
                $campaignParticipantBatch[] = [
                    'id' => (string) Str::uuid7(),
                    'campaign_id' => $campaignId,
                    'user_id' => $gm['id'],
                    'role' => ParticipantRole::Owner->value,
                    'status' => ParticipantStatus::Approved->value,
                    'join_source' => 'application',
                    'invitee_email' => null,
                    'benched_at' => null,
                    'waitlisted_at' => null,
                    'created_at' => $campaignCreatedAt,
                ];

                // Player participants
                foreach ($selected as $pid) {
                    $playerJoinedAt = $campaignCreatedAt->copy()->addDays(random_int(0, 5));

                    $campaignParticipantBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'campaign_id' => $campaignId,
                        'user_id' => $pid,
                        'role' => ParticipantRole::Player->value,
                        'status' => ParticipantStatus::Approved->value,
                        'join_source' => $joinSource,
                        'invitee_email' => $this->inviteeEmailForSource($pid, $joinSource),
                        'benched_at' => null,
                        'waitlisted_at' => null,
                        'created_at' => $playerJoinedAt,
                    ];

                    // Campaign application — tracks the application lifecycle
                    $campaignApplicationBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'campaign_id' => $campaignId,
                        'user_id' => $pid,
                        'status' => ParticipantStatus::Approved->value,
                        'message' => null,
                        'created_at' => $playerJoinedAt->copy()->subDays(random_int(1, 3)),
                        'updated_at' => $playerJoinedAt,
                    ];
                }

                // Overflow — use randomKeys instead of shuffle for consistency
                $overflowCount = random_int(0, 3);
                $overflowPool = array_values(array_diff($this->playerIds, $selected, [$gm['id']]));
                $overflowKeys = $this->randomKeys($overflowPool, min($overflowCount, count($overflowPool)));
                foreach (array_map(fn ($k) => $overflowPool[(int) $k], $overflowKeys) as $pid) {
                    $status = $isBench ? ParticipantStatus::Benched->value : ParticipantStatus::Waitlisted->value;

                    $overflowJoinedAt = $campaignCreatedAt->copy()->addDays(random_int(3, 10));

                    $campaignParticipantBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'campaign_id' => $campaignId,
                        'user_id' => $pid,
                        'role' => ParticipantRole::Player->value,
                        'status' => $status,
                        'join_source' => 'application',
                        'invitee_email' => null,
                        'benched_at' => $isBench ? $overflowJoinedAt : null,
                        'waitlisted_at' => $isBench ? null : $overflowJoinedAt,
                        'created_at' => $overflowJoinedAt,
                    ];

                    // Application matching the overflow participant's status
                    $campaignApplicationBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'campaign_id' => $campaignId,
                        'user_id' => $pid,
                        'status' => $isBench ? 'rejected' : 'pending',
                        'message' => null,
                        'created_at' => $overflowJoinedAt->copy()->subDays(random_int(1, 3)),
                        'updated_at' => $overflowJoinedAt,
                    ];
                }

                // Session counter threads through every session in this campaign
                // so numbering is continuous (1, 2, 3, 4, …) rather than
                // restarting at 1 for the future block. TTRPG session zero is
                // #1; gatherings have no session zero and start at 1.
                $sessionCounter = 0;

                // ── Session Zero (TTRPG only — gatherings have no session zero) ──
                $szCompleted = false;
                $szId = null;
                $szDate = null;
                $attendedPids = [];

                if (! $isGathering) {
                    $baseDate = now(community_timezone())->subDays(random_int(7, 21));
                    $szId = (string) Str::uuid7();
                    $szDate = $baseDate->copy()->addDays(random_int(0, 7))->setTime($timeHour, $timeMinute)->setTimezone('UTC');
                    // Cancelled campaigns have cancelled session zeros; otherwise 75% completed
                    $szCompleted = $campaignStatus !== 'cancelled' && mt_rand() / mt_getrandmax() < 0.75;
                    $szStatus = $campaignStatus === 'cancelled'
                        ? GameStatus::Canceled->value
                        : ($szCompleted ? GameStatus::Completed->value : GameStatus::Scheduled->value);
                    $sessionCounter = 1;

                    $gameBatch[] = [
                        'id' => $szId,
                        'owner_id' => $gm['id'],
                        'campaign_id' => $campaignId,
                        'game_system_id' => $representativeSystemId,
                        'name' => json_encode([$language => ($language === 'de' ? 'Session Zero: Charaktere & Weltenbau' : 'Session Zero: Character & World Building').' '.self::MARKER]),
                        'description' => json_encode([$language => self::SESSION_ZERO_DESC[$language].' '.self::MARKER]),
                        'host_note' => null,
                        'game_type' => $gameType->value,
                        'date_time' => $szDate,
                        'expected_duration' => 2.5, // session zero is shorter than play sessions
                        'location_id' => $locationId,
                        'location' => $this->buildLocationJson($locationId),
                        'status' => $szStatus,
                        'visibility' => $visibility->value,
                        'experience_level' => $campaignExpLevel,
                        'min_players' => $minPlayers,
                        'max_players' => $maxPlayers,
                        'bench_mode' => $isBench,
                        'vibe_flags' => json_encode($this->randomVibes($vibeType)),
                        'safety_rules' => json_encode(['tools' => $safetyTools]),
                        'language' => $language,
                        'attendance_resolved_at' => $szCompleted ? $szDate->copy()->addDay() : null,
                        'attendance_resolution_method' => $szCompleted ? 'manual' : null,
                        'created_at' => $szDate->copy()->subDays(7),
                        'updated_at' => $szDate,
                    ];

                    if ($szCompleted) {
                        $this->recapQueue[] = [
                            'game_id' => $szId,
                            'campaign_id' => $campaignId,
                            'owner_id' => $gm['id'],
                            'body' => self::RECAPS[$language][array_rand(self::RECAPS[$language])].' '.self::MARKER,
                        ];
                    }

                    foreach ($campaignParticipants as $pid) {
                        // Attendance randomization: 90% attended, 10% no-show for completed sessions
                        $attendance = null;
                        if ($szCompleted && $pid !== $gm['id']) {
                            $attendance = mt_rand() / mt_getrandmax() < 0.90
                                ? AttendanceStatus::Attended->value
                                : AttendanceStatus::NoShow->value;
                        } elseif ($szCompleted) {
                            $attendance = AttendanceStatus::Attended->value; // GM always attended
                        }

                        // Track who actually attended for survey seeding
                        if ($szCompleted && ($attendance === AttendanceStatus::Attended->value || $pid === $gm['id'])) {
                            $attendedPids[] = $pid;
                        }

                        $szParticipantCreatedAt = $szDate->copy()->subDays(random_int(1, 7));
                        $gameParticipantBatch[] = [
                            'id' => (string) Str::uuid7(),
                            'game_id' => $szId,
                            'user_id' => $pid,
                            'role' => $pid === $gm['id'] ? ParticipantRole::Owner->value : ParticipantRole::Player->value,
                            'status' => ParticipantStatus::Approved->value,
                            'attendance_status' => $attendance,
                            'join_source' => $joinSource,
                            'invitee_email' => $pid !== $gm['id'] ? $this->inviteeEmailForSource($pid, $joinSource) : null,
                            'benched_at' => null,
                            'waitlisted_at' => null,
                            'created_at' => $szParticipantCreatedAt,
                            // Raw DB insert bypasses GameParticipantObserver::saving(),
                            // so stamp approved_at explicitly — the agreement lock (D314) reads it.
                            'approved_at' => $szParticipantCreatedAt,
                        ];

                        // Game application for each campaign session participant (skip GM — owners don't apply)
                        if ($pid !== $gm['id']) {
                            $gameApplicationBatch[] = [
                                'id' => (string) Str::uuid7(),
                                'game_id' => $szId,
                                'user_id' => $pid,
                                'status' => ParticipantStatus::Approved->value,
                                'message' => null,
                                'created_at' => $szDate->copy()->subDays(random_int(3, 14)),
                                'updated_at' => $szDate->copy()->subDays(random_int(1, 7)),
                            ];
                        }
                    }
                    $totalSessions++;

                    // Track non-cancelled public/protected session zeros for short links
                    if ($szStatus !== GameStatus::Canceled->value && $visibility !== Visibility::Private) {
                        $this->campaignSessionGames[] = ['game_id' => $szId, 'owner_id' => $gm['id']];
                    }

                    // Track completed session zeros for survey seeding and review generation
                    if ($szCompleted) {
                        // Exclude GM from survey participants — surveys are for players
                        $surveyParticipantIds = array_values(array_filter($attendedPids, fn ($pid) => $pid !== $gm['id']));
                        // Also fed into completedGames so createReviews() generates TTRPG reviews
                        $this->completedGames[] = [
                            'game_id' => $szId,
                            'owner_id' => $gm['id'],
                            'language' => $language,
                            'participant_ids' => $surveyParticipantIds,
                            'is_session_zero' => true,
                            'campaign_id' => null,
                        ];

                        // Queue attendance reports for session zero participants
                        foreach ($surveyParticipantIds as $pid) {
                            $this->attendanceReportQueue[] = [
                                'game_id' => $szId,
                                'owner_id' => $gm['id'],
                                'reported_id' => $pid,
                                'attendance' => AttendanceStatus::Attended->value,
                            ];
                        }

                        // Track campaign for campaign-level reviews only when campaign is completed
                        if ($campaignStatus === 'completed') {
                            $this->completedCampaignsForReview[] = [
                                'campaign_id' => $campaignId,
                                'owner_id' => $gm['id'],
                                'participant_ids' => array_values(array_filter(
                                    $campaignParticipants,
                                    fn ($pid) => $pid !== $gm['id']
                                )),
                                'language' => $language,
                            ];
                        }
                    }
                }

                // ── Completed past sessions (active & completed campaigns) ──
                $pastSessionCount = $campaignStatus === 'cancelled' ? 0
                    : random_int(1, 3);
                // Pre-generate one random days-ago per past session (hoisted:
                // maxDaysAgo is invariant across iterations), sorted descending
                // so session numbers increase monotonically with recency — the
                // earliest-numbered past session is oldest (just after session
                // zero), each later one more recent (towards now). Without this,
                // independent random values left "Session 3" older than
                // "Session 2", jumbling the detail page's chronological sort.
                $maxDaysAgo = max(3, ($szDate !== null ? $szDate->diffInDays(now()) : 21) - 1);
                $pastDaysAgoSequence = [];
                for ($i = 0; $i < $pastSessionCount; $i++) {
                    $pastDaysAgoSequence[] = random_int(3, (int) $maxDaysAgo);
                }
                rsort($pastDaysAgoSequence);
                for ($p = 1; $p <= $pastSessionCount; $p++) {
                    $pastDaysAgo = $pastDaysAgoSequence[$p - 1];
                    $pastDate = now(community_timezone())->subDays($pastDaysAgo)->setTime($timeHour, $timeMinute)->setTimezone('UTC');
                    $pId = (string) Str::uuid7();
                    $sessionCounter++;
                    $sessionNum = $sessionCounter;

                    if ($isGathering) {
                        $sessionLabel = $language === 'de' ? "Spieleabend {$sessionNum}" : "Game Night {$sessionNum}";
                        $sessionDesc = $language === 'de'
                            ? 'Offener Spieleabend — bring Dein Lieblingsspiel mit. '.self::MARKER
                            : 'Open game night — bring your favourite games. '.self::MARKER;
                    } else {
                        $sessionLabel = $language === 'de' ? "Runde {$sessionNum}" : "Game {$sessionNum}";
                        $sessionDesc = $language === 'de'
                            ? "Abgeschlossene Runde {$sessionNum} der Kampagne. ".self::MARKER
                            : "Completed game {$sessionNum} of the campaign. ".self::MARKER;
                    }

                    // ~3% of past sessions were cancelled
                    $isPastCancelled = mt_rand() / mt_getrandmax() < 0.03;
                    $pStatus = $isPastCancelled
                        ? GameStatus::Canceled->value
                        : GameStatus::Completed->value;

                    $gameBatch[] = [
                        'id' => $pId,
                        'owner_id' => $gm['id'],
                        'campaign_id' => $campaignId,
                        'game_system_id' => $representativeSystemId,
                        'name' => json_encode([$language => $sessionLabel.' '.self::MARKER]),
                        'description' => json_encode([$language => $sessionDesc]),
                        'host_note' => $hostNote,
                        'game_type' => $gameType->value,
                        'date_time' => $pastDate,
                        'expected_duration' => $sessionDuration,
                        'location_id' => $locationId,
                        'location' => $this->buildLocationJson($locationId),
                        'status' => $pStatus,
                        'visibility' => $visibility->value,
                        'experience_level' => $campaignExpLevel,
                        'min_players' => $minPlayers,
                        'max_players' => $maxPlayers,
                        'bench_mode' => $isBench,
                        'vibe_flags' => json_encode($this->randomVibes($vibeType)),
                        'safety_rules' => json_encode(['tools' => ['lines_and_veils', 'x-card']]),
                        'language' => $language,
                        'attendance_resolved_at' => $isPastCancelled ? null : $pastDate->copy()->addDay(),
                        'attendance_resolution_method' => $isPastCancelled ? null : 'manual',
                        'created_at' => $pastDate->copy()->subDays(random_int(3, 7)),
                        'updated_at' => $pastDate,
                    ];

                    if (! $isPastCancelled) {
                        $this->recapQueue[] = [
                            'game_id' => $pId,
                            'campaign_id' => $campaignId,
                            'owner_id' => $gm['id'],
                            'body' => self::RECAPS[$language][array_rand(self::RECAPS[$language])].' '.self::MARKER,
                        ];
                    }

                    // Queue extra system pivots for multi-system gathering sessions
                    foreach (array_slice($systemIds, 1) as $extraSid) {
                        $this->pendingGameSystemPivots[] = [
                            'game_id' => $pId,
                            'game_system_id' => $extraSid,
                        ];
                    }

                    $pastAttendedPids = [];
                    foreach ($campaignParticipants as $pid) {
                        $attendance = null;
                        if (! $isPastCancelled && $pid === $gm['id']) {
                            $attendance = AttendanceStatus::Attended->value;
                        } elseif (! $isPastCancelled) {
                            $attendance = mt_rand() / mt_getrandmax() < 0.90
                                ? AttendanceStatus::Attended->value
                                : AttendanceStatus::NoShow->value;
                        }

                        if (! $isPastCancelled && $attendance === AttendanceStatus::Attended->value) {
                            $pastAttendedPids[] = $pid;
                        }

                        $sessionJoinSource = $joinSource;
                        if ($pid !== $gm['id'] && mt_rand() / mt_getrandmax() < 0.20) {
                            $sessionJoinSource = $this->joinSourceForVisibility($visibility->value, false);
                        }

                        $pastParticipantCreatedAt = $pastDate->copy()->subDays(random_int(1, 5));
                        $gameParticipantBatch[] = [
                            'id' => (string) Str::uuid7(),
                            'game_id' => $pId,
                            'user_id' => $pid,
                            'role' => $pid === $gm['id'] ? ParticipantRole::Owner->value : ParticipantRole::Player->value,
                            'status' => ParticipantStatus::Approved->value,
                            'attendance_status' => $attendance,
                            'join_source' => $sessionJoinSource,
                            'invitee_email' => $pid !== $gm['id'] ? $this->inviteeEmailForSource($pid, $sessionJoinSource) : null,
                            'benched_at' => null,
                            'waitlisted_at' => null,
                            'created_at' => $pastParticipantCreatedAt,
                            'approved_at' => $pastParticipantCreatedAt,
                        ];

                        if ($pid !== $gm['id']) {
                            $gameApplicationBatch[] = [
                                'id' => (string) Str::uuid7(),
                                'game_id' => $pId,
                                'user_id' => $pid,
                                'status' => ParticipantStatus::Approved->value,
                                'message' => null,
                                'created_at' => $pastDate->copy()->subDays(random_int(3, 10)),
                                'updated_at' => $pastDate->copy()->subDays(random_int(1, 5)),
                            ];
                        }
                    }
                    $totalSessions++;

                    if (! $isPastCancelled) {
                        // Feed completed past sessions into review generation
                        $this->completedGames[] = [
                            'game_id' => $pId,
                            'owner_id' => $gm['id'],
                            'participant_ids' => $pastAttendedPids,
                            'language' => $language,
                            'is_session_zero' => false,
                            'campaign_id' => $campaignId,
                        ];

                        // Queue attendance reports for attended players
                        foreach ($pastAttendedPids as $pid) {
                            if ($pid === $gm['id']) {
                                continue;
                            }
                            $this->attendanceReportQueue[] = [
                                'game_id' => $pId,
                                'owner_id' => $gm['id'],
                                'reported_id' => $pid,
                                'attendance' => AttendanceStatus::Attended->value,
                            ];
                        }
                        // Also generate NoShow reports for no-show players
                        $noShowPids = array_values(array_filter(
                            $campaignParticipants,
                            fn ($pid) => $pid !== $gm['id'] && ! in_array($pid, $pastAttendedPids, true)
                        ));
                        foreach ($noShowPids as $pid) {
                            $this->attendanceReportQueue[] = [
                                'game_id' => $pId,
                                'owner_id' => $gm['id'],
                                'reported_id' => $pid,
                                'attendance' => AttendanceStatus::NoShow->value,
                            ];
                        }
                    }

                    // Track non-cancelled public/protected past sessions for short links
                    if ($pStatus !== GameStatus::Canceled->value && $visibility !== Visibility::Private) {
                        $this->campaignSessionGames[] = ['game_id' => $pId, 'owner_id' => $gm['id']];
                    }
                }

                // ── Future sessions (active campaigns get 3-5, others 0-1) ──
                $futureCount = $campaignStatus === 'active' ? random_int(3, 5) : random_int(0, 1);
                for ($f = 1; $f <= $futureCount; $f++) {
                    $futureDate = now(community_timezone())->addDays($f * $cadenceDays)->setTime($timeHour, $timeMinute)->setTimezone('UTC');
                    $sId = (string) Str::uuid7();
                    $sessionCounter++;
                    $sessionNum = $sessionCounter;

                    if ($isGathering) {
                        $sessionLabel = $language === 'de' ? "Spieleabend {$sessionNum}" : "Game Night {$sessionNum}";
                        $sessionDesc = $language === 'de'
                            ? 'Nächster Spieleabend — alle willkommen. '.self::MARKER
                            : 'Next game night — everyone welcome. '.self::MARKER;
                    } else {
                        $sessionLabel = $language === 'de' ? "Runde {$sessionNum}" : "Game {$sessionNum}";
                        $sessionDesc = $language === 'de'
                            ? "Runde {$sessionNum} der Kampagne. ".self::MARKER
                            : "Game {$sessionNum} of the campaign. ".self::MARKER;
                    }

                    // Cancelled campaigns have all future sessions cancelled too
                    if ($campaignStatus === 'cancelled') {
                        $fStatus = GameStatus::Canceled->value;
                    } else {
                        // ~3% of future sessions are cancelled
                        $fStatus = mt_rand() / mt_getrandmax() < 0.03
                            ? GameStatus::Canceled->value
                            : GameStatus::Scheduled->value;
                    }

                    $gameBatch[] = [
                        'id' => $sId,
                        'owner_id' => $gm['id'],
                        'campaign_id' => $campaignId,
                        'game_system_id' => $representativeSystemId,
                        'name' => json_encode([$language => $sessionLabel.' '.self::MARKER]),
                        'description' => json_encode([$language => $sessionDesc]),
                        'host_note' => $hostNote,
                        'game_type' => $gameType->value,
                        'date_time' => $futureDate,
                        'expected_duration' => $sessionDuration,
                        'location_id' => $locationId,
                        'location' => $this->buildLocationJson($locationId),
                        'status' => $fStatus,
                        'visibility' => $visibility->value,
                        'experience_level' => $campaignExpLevel,
                        'min_players' => $minPlayers,
                        'max_players' => $maxPlayers,
                        'bench_mode' => $isBench,
                        'vibe_flags' => json_encode($this->randomVibes($vibeType)),
                        'safety_rules' => json_encode(['tools' => ['lines_and_veils', 'x-card']]),
                        'language' => $language,
                        'created_at' => $campaignCreatedAt->copy()->addDays(random_int(5, 12)),
                        'updated_at' => now(),
                    ];

                    // Queue extra system pivots for multi-system gathering sessions
                    foreach (array_slice($systemIds, 1) as $extraSid) {
                        $this->pendingGameSystemPivots[] = [
                            'game_id' => $sId,
                            'game_system_id' => $extraSid,
                        ];
                    }

                    foreach ($campaignParticipants as $pid) {
                        // Diversify join sources: ~80% use campaign's join source, ~20% get a random valid one
                        $sessionJoinSource = $joinSource;
                        if ($pid !== $gm['id'] && mt_rand() / mt_getrandmax() < 0.20) {
                            $sessionJoinSource = $this->joinSourceForVisibility($visibility->value, false);
                        }

                        // Players join scheduled sessions over time — spread
                        // approved_at so the agreement lock's "Locked since"
                        // time and the former-roster re-invite order are not
                        // uniform in demo data.
                        $futureParticipantCreatedAt = $campaignCreatedAt->copy()->addDays(random_int(5, 12));
                        $gameParticipantBatch[] = [
                            'id' => (string) Str::uuid7(),
                            'game_id' => $sId,
                            'user_id' => $pid,
                            'role' => $pid === $gm['id'] ? ParticipantRole::Owner->value : ParticipantRole::Player->value,
                            'status' => ParticipantStatus::Approved->value,
                            'attendance_status' => null,
                            'join_source' => $sessionJoinSource,
                            'invitee_email' => $pid !== $gm['id'] ? $this->inviteeEmailForSource($pid, $sessionJoinSource) : null,
                            'benched_at' => null,
                            'waitlisted_at' => null,
                            'created_at' => $futureParticipantCreatedAt,
                            'approved_at' => $futureParticipantCreatedAt,
                        ];

                        // Game application for each campaign session participant (skip GM — owners don't apply)
                        if ($pid !== $gm['id']) {
                            $gameApplicationBatch[] = [
                                'id' => (string) Str::uuid7(),
                                'game_id' => $sId,
                                'user_id' => $pid,
                                'status' => ParticipantStatus::Approved->value,
                                'message' => null,
                                'created_at' => $campaignCreatedAt->copy()->addDays(random_int(3, 10)),
                                'updated_at' => $campaignCreatedAt->copy()->addDays(random_int(5, 12)),
                            ];
                        }
                    }

                    // Add 1-2 pending applications from non-members for active campaigns
                    if ($campaignStatus === 'active' && $fStatus !== GameStatus::Canceled->value) {
                        $nonMembers = array_values(array_diff($this->playerIds, $campaignParticipants));
                        $pendingCount = random_int(0, 2);
                        $pendingKeys = $this->randomKeys($nonMembers, min($pendingCount, count($nonMembers)));
                        foreach ($pendingKeys as $k) {
                            $pStatus = mt_rand() / mt_getrandmax() < 0.30 ? 'rejected' : 'pending';
                            $msgPool = [
                                'en' => ['Would love to join this campaign!', 'Experienced player, interested!', null, null],
                                'de' => ['Würde gerne der Kampagne beitreten!', 'Erfahrener Spieler, Interesse!', null, null],
                            ];
                            $msgs = $msgPool[$language];
                            $gameApplicationBatch[] = [
                                'id' => (string) Str::uuid7(),
                                'game_id' => $sId,
                                'user_id' => $nonMembers[(int) $k],
                                'status' => $pStatus,
                                'message' => $msgs[array_rand($msgs)],
                                'created_at' => now()->subDays(random_int(1, 3)),
                                'updated_at' => $pStatus === 'rejected' ? now()->subDays(random_int(0, 2)) : null,
                            ];
                        }
                    }
                    $totalSessions++;

                    // Track non-cancelled public/protected future sessions for short links
                    if ($fStatus !== GameStatus::Canceled->value && $visibility !== Visibility::Private) {
                        $this->campaignSessionGames[] = ['game_id' => $sId, 'owner_id' => $gm['id']];
                    }

                    // Flush large batches — games before participants for FK
                    $needFlush = count($gameParticipantBatch) >= 500
                        || count($gameApplicationBatch) >= 500
                        || count($gameBatch) >= 500;
                    if ($needFlush) {
                        $this->dryInsertMany('games', $gameBatch);
                        $gameBatch = [];
                        $this->dryInsertMany('game_participants', $gameParticipantBatch);
                        $gameParticipantBatch = [];
                        if ($gameApplicationBatch !== []) {
                            $this->dryInsertMany('game_applications', $gameApplicationBatch);
                            $gameApplicationBatch = [];
                        }
                    }
                }

                $totalCampaigns++;
                $flushAll();
            }

            $bar->advance();
        }

        // Flush remaining batches
        $flushAll();

        $bar->finish();
        $this->newLine();
        $this->info("Created {$totalCampaigns} campaigns with {$totalSessions} sessions ({$totalGatherings} gatherings).");
    }

    // =========================================================================
    // EVENTS
    // =========================================================================

    /**
     * The demo's events (EVENTS) with their tables, registrations and
     * announcements. Until 2026-12-06 the only demo events were the badge
     * cohort's fixtures, named "Demo Table Night 1.1" with a placeholder
     * for text.
     *
     * A table is a game under the event: public, scheduled, at the event's
     * venue and on one of its days, hosted by a demo organizer — of the
     * city where there is one, otherwise of any hub (see the fallback
     * below). Every event is created at any scale; one is skipped only when
     * there is no organizer, venue or game system at all.
     * Rows are inserted directly — the way the rest of this seeder writes —
     * so no model event fires and no registrant is mailed.
     */
    private function createEvents(): void
    {
        $this->newLine();
        $this->info('Creating the demo events...');

        $now = Carbon::now(community_timezone());
        $eventBatch = [];
        $gameBatch = [];
        $participantBatch = [];
        $registrationBatch = [];
        $announcementBatch = [];

        foreach (self::EVENTS as $spec) {
            $city = $spec['city'];
            // An organiser's home city is not where every event they run is
            // held: a city without a demo organiser (possible at small scales,
            // when the few game masters are spread over the hubs at random)
            // borrows one, so the catalogue does not shrink with --gms.
            $organizers = array_values(array_filter($this->gmInfo, fn (array $gm): bool => $gm['city'] === $city));

            if ($organizers === []) {
                $organizers = $this->gmInfo;
            }
            $venue = array_values(array_filter(self::VENUES[$city], fn (array $venue): bool => $venue['name'] === $spec['venue']))[0] ?? null;
            $venueId = $this->venueIdsByName[$city][$spec['venue']] ?? null;
            $pool = $this->boardGamePool !== [] ? $this->boardGamePool : $this->ttrpgPool;

            if ($organizers === [] || $venue === null || $venueId === null || $pool === []) {
                $this->warn("No organizer, venue or game system for the event {$spec['name']} — skipped.");

                continue;
            }

            $language = $spec['language'];
            $organizer = $organizers[0];
            $eventId = (string) Str::uuid7();
            $firstDay = $now->copy()->addDays($spec['days'][0])->setTime(10, 0);
            $lastDay = $now->copy()->addDays($spec['days'][1])->setTime(22, 0);
            $opensAt = $now->copy()->addDays($spec['registration'][0])->setTime(9, 0);
            $closesAt = $firstDay->copy()->subDays($spec['registration'][1])->setTime(18, 0);

            // The page prints each schedule entry as "date time" over its title.
            $dateFormat = $language === 'de' ? 'ddd, D. MMM' : 'ddd, D MMM';

            $schedule = array_map(function (array $item) use ($firstDay, $language, $dateFormat): array {
                $day = $firstDay->copy()->addDays($item['day']);
                $day->locale($language);

                return [
                    'date' => $day->isoFormat($dateFormat),
                    'time' => $item['time'],
                    'title' => $item['title'],
                ];
            }, $spec['schedule']);

            $eventBatch[] = [
                'id' => $eventId,
                'name' => json_encode([$language => $spec['name'].' '.self::MARKER]),
                'slug' => Str::slug($spec['name']).'-'.Str::random(6),
                'description' => json_encode([$language => $spec['about']]),
                'short_description' => json_encode([$language => $spec['short']]),
                'type' => $spec['type'],
                'status' => $spec['status'],
                'venue_name' => $venue['name'],
                'venue_address' => $venue['address'],
                'city' => $city,
                'postal_code' => $venue['plz'],
                'country' => 'DEU',
                'start_date' => $firstDay->toDateString(),
                'end_date' => $lastDay->toDateString(),
                'registration_opens_at' => $opensAt->copy()->setTimezone('UTC'),
                'registration_closes_at' => $closesAt->copy()->setTimezone('UTC'),
                'max_participants' => $spec['max'],
                'individual_registration_fee' => $spec['fee'],
                'early_bird_discount' => $spec['early_bird'] ?? null,
                'early_bird_deadline' => isset($spec['early_bird']) ? $firstDay->copy()->subDays(14)->setTime(23, 59)->setTimezone('UTC') : null,
                'contact_email' => $this->userEmailMap[$organizer['id']] ?? null,
                'contact_phone' => $spec['phone'],
                'rules' => json_encode($spec['rules']),
                'schedule' => json_encode($schedule),
                'is_public' => true,
                'is_featured' => $spec['featured'] ?? false,
                'language' => $language,
                'organizer_id' => $organizer['id'],
                'location_id' => $venueId,
                'created_at' => $now->copy()->subDays(20)->setTimezone('UTC'),
                'updated_at' => now(),
            ];

            // Three tables in three slots, each another host and another game.
            $slotLabels = $language === 'de' ? ['Vormittagstisch', 'Nachmittagstisch', 'Abendtisch'] : ['morning table', 'afternoon table', 'evening table'];
            $slotHours = [11, 15, 19];
            $hosts = $organizers;
            shuffle($hosts);
            $systems = $this->randomKeys($pool, min(3, count($pool)));

            foreach (array_slice($slotHours, 0, count($systems)) as $slot => $hour) {
                $system = $pool[$systems[$slot]];
                $host = $hosts[$slot % count($hosts)];
                $gameId = (string) Str::uuid7();
                $tableName = $system['name'].' — '.$slotLabels[$slot];

                $gameBatch[] = [
                    'id' => $gameId,
                    'owner_id' => $host['id'],
                    'campaign_id' => null,
                    'event_id' => $eventId,
                    'game_system_id' => $system['id'],
                    'name' => json_encode([$language => $tableName.' '.self::MARKER]),
                    'description' => json_encode([$language => ($language === 'de'
                        ? "Begleiteter Tisch bei „{$spec['name']}“. Der Game Master bringt das Spiel mit und erklärt es; die Plätze werden nach der Anmeldung vergeben."
                        : "A hosted table at {$spec['name']}. The host brings the game and teaches it; seats are picked after you register.").' '.self::MARKER]),
                    'game_type' => GameType::BoardGame->value,
                    'date_time' => $firstDay->copy()->setTime($hour, 0)->setTimezone('UTC'),
                    'expected_duration' => 4,
                    'location_id' => $venueId,
                    'location' => $this->buildLocationJson($venueId),
                    'status' => GameStatus::Scheduled->value,
                    'visibility' => Visibility::Public->value,
                    'experience_level' => ExperienceLevel::All->value,
                    'min_players' => $system['min'],
                    'max_players' => $system['max'],
                    'bench_mode' => false,
                    'vibe_flags' => json_encode($this->randomVibes('board')),
                    'safety_rules' => json_encode([]),
                    'language' => $language,
                    'host_note' => $language === 'de'
                        ? 'Tisch '.($slot + 1).' im Erdgeschoss — bring Würfel mit, wenn Du welche hast; das Spiel bringt der Game Master.'
                        : 'Table '.($slot + 1).' on the ground floor — bring dice if you have them; the host brings the game.',
                    'created_at' => $now->copy()->subDays(18)->setTimezone('UTC'),
                    'updated_at' => now(),
                ];

                $participantBatch[] = [
                    'id' => (string) Str::uuid7(),
                    'game_id' => $gameId,
                    'user_id' => $host['id'],
                    'role' => ParticipantRole::Owner->value,
                    'status' => ParticipantStatus::Approved->value,
                    'attendance_status' => null,
                    'join_source' => 'application',
                    'invitee_email' => null,
                    'benched_at' => null,
                    'waitlisted_at' => null,
                    'created_at' => $now->copy()->subDays(18)->setTimezone('UTC'),
                    'approved_at' => $now->copy()->subDays(18)->setTimezone('UTC'),
                ];
                $this->scheduledBoardGames[] = ['game_id' => $gameId, 'owner_id' => $host['id']];
            }

            // Registrations: a free event confirms at once; a paid one has
            // paid and pending seats and one cancellation with a refund.
            $cityPlayers = array_values(array_filter($this->playerIds, fn (string $id): bool => ($this->userCityMap[$id] ?? null) === $city));
            shuffle($cityPlayers);
            $registrants = array_slice($cityPlayers, 0, $spec['registrations']);
            $paidUntil = (int) ceil(count($registrants) * 0.55);
            $pendingUntil = $paidUntil + (int) floor(count($registrants) * 0.25);

            foreach ($registrants as $index => $playerId) {
                $registrationId = (string) Str::uuid7();
                $registeredAt = $opensAt->copy()->addMinutes(random_int(60, max(61, (int) ($now->copy()->diffInMinutes($opensAt, false) * -1))));
                $isPaid = $spec['fee'] > 0;

                $registrationBatch[] = [
                    'id' => $registrationId,
                    'event_id' => $eventId,
                    'user_id' => $playerId,
                    'status' => $isPaid && $index >= $paidUntil ? ($index < $pendingUntil ? 'pending' : 'cancelled') : 'confirmed',
                    'payment_status' => ! $isPaid ? 'not_required' : ($index < $paidUntil ? 'paid' : ($index < $pendingUntil ? 'pending' : 'refunded')),
                    'payment_id' => $isPaid && $index < $paidUntil ? 'txn_demo_'.Str::lower(Str::random(12)) : null,
                    'notes' => null,
                    'internal_notes' => null,
                    'confirmed_at' => $isPaid && $index >= $paidUntil ? null : $registeredAt,
                    'cancelled_at' => $isPaid && $index >= $pendingUntil ? $registeredAt->copy()->addDays(1) : null,
                    'created_at' => $registeredAt->setTimezone('UTC'),
                    'updated_at' => $registeredAt->setTimezone('UTC'),
                ];

                if (($isPaid && $index < $paidUntil) || (! $isPaid && $index < $paidUntil + 2)) {
                    $this->eventRegistrationIds[] = $registrationId;
                }
            }

            foreach ($spec['announcements'] as $announcement) {
                $announcementId = (string) Str::uuid7();
                $postedAt = $opensAt->copy()->addHours(random_int(2, 240));

                $announcementBatch[] = [
                    'id' => $announcementId,
                    'event_id' => $eventId,
                    'author_id' => $organizer['id'],
                    'title' => json_encode([$language => $announcement['title']]),
                    'content' => json_encode([$language => $announcement['content']]),
                    'is_pinned' => $announcement['pinned'],
                    'is_published' => true,
                    'visibility' => $announcement['visibility'],
                    'created_at' => $postedAt->setTimezone('UTC'),
                    'updated_at' => $postedAt->setTimezone('UTC'),
                ];

                if ($announcement['visibility'] === 'all') {
                    $this->eventAnnouncementIds[] = $announcementId;
                }
            }
        }

        $this->dryInsertMany('events', $eventBatch);
        $this->dryInsertMany('games', $gameBatch);
        $this->dryInsertMany('game_participants', $participantBatch);
        $this->dryInsertMany('event_registrations', $registrationBatch);
        $this->dryInsertMany('event_announcements', $announcementBatch);

        $this->info('Created '.count($eventBatch).' events with '.count($gameBatch).' tables, '.count($registrationBatch).' registrations and '.count($announcementBatch).' announcements.');
    }

    /**
     * A member hearing that their registration is confirmed, and the event's
     * public announcement reaching someone who is going.
     *
     * @return list<array{string, BaseNotification}>
     */
    private function eventStories(): array
    {
        $stories = [];
        $registrations = EventRegistration::query()->with('event')->whereIn('id', $this->eventRegistrationIds)->get();
        $users = $this->storyUsers(self::stringIds($registrations->pluck('user_id')->all()));

        foreach ($registrations as $registration) {
            if ($users->has($registration->user_id)) {
                $stories[] = [$registration->user_id, new EventRegistrationConfirmed($registration)];
            }
        }

        $announcements = EventAnnouncement::query()->with('event')->whereIn('id', $this->eventAnnouncementIds)->get();
        $byEvent = $registrations->groupBy('event_id');

        foreach ($announcements as $announcement) {
            $registration = $byEvent->get($announcement->event_id)?->first();
            $event = $announcement->event;

            if ($registration !== null && $event !== null && $users->has($registration->user_id)) {
                $stories[] = [$registration->user_id, new EventAnnouncementPublished($announcement, $event)];
            }
        }

        return $stories;
    }

    // =========================================================================
    // BADGE COHORT FIXTURES (M069/S05/T5)
    // =========================================================================

    /**
     * Deterministic badge-cohort fixtures for the S05 roadmap demo: a
     * fresh demo environment produces Founding Table, Debut, First Seat,
     * Still Rolling, Guild Linked, Regulars' Table, Trusted Organizer and
     * Mentor holds through badges:sync + badges:sweep, while Chartered and
     * Campaign Compleat stay registered-but-dormant (D189).
     *
     * Five blocks, all bulk-INSERT shaped like the rest of this command:
     *
     *  - Still Rolling: three marker GMs hosting tables ~1950/~1200/~400
     *    days back → deterministic year_5/year_3/year_1 tenures.
     *  - Regulars' Table: one GM+player pair with attended, resolved
     *    sessions at 30/70/110 days back — 40-day gaps can never collapse
     *    into one calendar month, so the pair spans three covered months.
     *  - Mentor (D190): one GM + five distinct players whose earliest
     *    attended session with that GM — the earliest of anything this GM
     *    hosts — is the one each of them reviewed 5/5 published. D190 keys
     *    on the FIRST attended session, not exclusivity: reviewers may
     *    also attend and review later sessions with this GM (shared with
     *    the still-rolling/regulars blocks); only the first-session 5/5
     *    review qualifies.
     *  - Guild Linked (D209): one live guild with a qualifying 45-day
     *    opt-in, plus the negatives (15-day opt-in, aged opt-in on a
     *    paused guild).
     *  - Trusted Organizer (D206/D207): in the most recent CLOSED quarter,
     *    one organizer with three completed events + an announced
     *    cancellation whose linked tables carry deterministic 5/4 reviews
     *    (avg 4.5), and a second organizer disqualified by one SILENT
     *    cancellation (25% unannounced rate).
     */
    private function createBadgeCohortFixtures(): void
    {
        $this->newLine();
        $this->info('Creating badge cohort fixtures (still rolling, guild linked, trusted organizer, mentor, regulars table)...');

        // Toy-scale floor: the proof run seeds --users=25 --gms=3, which
        // yields exactly three GMs and 22 players — enough for every block.
        if (count($this->gmInfo) < 3 || count($this->playerIds) < 15
            || ($this->boardGamePool === [] && $this->ttrpgPool === [])) {
            $this->warn('Not enough GMs, players, or game systems for badge cohort fixtures. Skipping.');

            return;
        }

        $pool = $this->boardGamePool !== [] ? $this->boardGamePool : $this->ttrpgPool;
        /** @var array{id: string, name: string, min: int, max: int, dur?: int} $system */
        $system = $pool[array_key_first($pool)];

        $veteranGm = $this->gmInfo[0];
        $eventGm = $this->gmInfo[1];
        $mentorGm = $this->gmInfo[2];

        /** @var list<array<string, mixed>> $games */
        $games = [];
        /** @var list<array<string, mixed>> $participants */
        $participants = [];
        /** @var list<array<string, mixed>> $reviews */
        $reviews = [];
        /** @var list<array<string, mixed>> $events */
        $events = [];
        /** @var list<array<string, mixed>> $announcements */
        $announcements = [];
        /** @var list<array<string, mixed>> $registrations */
        $registrations = [];

        // ── Still Rolling: marker tenures of ~5.3 / ~3.3 / ~1.1 years ──
        $oldGamePlayers = [$this->playerIds[8], $this->playerIds[9], $this->playerIds[10]];
        $stillRollingMarkers = [
            [$veteranGm, 1950],
            [$eventGm, 1200],
            [$mentorGm, 400],
        ];

        foreach ($stillRollingMarkers as $i => [$gm, $daysAgo]) {
            $date = Carbon::now()->subDays($daysAgo)->setTime(18, 0);
            $gameId = (string) Str::uuid7();

            $games[] = $this->badgeCohortGameRow($gameId, $gm['id'], $date, $system, 'Anniversary Table '.($i + 1));
            $participants[] = $this->badgeCohortParticipantRow($gameId, $gm['id'], $date, true);
            $participants[] = $this->badgeCohortParticipantRow($gameId, $oldGamePlayers[$i], $date, false);

            // Keep the marker GM's account older than their first table so
            // a multi-year tenure reads coherently (createUsers stamps
            // created_at at most 180 days back).
            if (! $this->dryRun) {
                DB::table('users')->where('id', $gm['id'])->update(['created_at' => $date->copy()->subDays(30)]);
            }
        }

        // ── Regulars' Table: the pair's six covered months ──
        // Calendar-month anchors (the 5th of each of the last six FULL
        // months), NOT fixed day offsets: now-110/70/30 spacing produced
        // non-consecutive covered months on some days-of-month (e.g. Nov 2:
        // Jul, [gap Aug], Sep, Oct) — bronze's consecutive-month walker then
        // needed noise-month luck and the cohort flaked (2026-11-01 CI,
        // 2026-11-02 gate). Month arithmetic is consecutive by construction.
        //
        // SIX anchors, not three (2026-11-06 CI flake): the walker forgives
        // the open current month's miss only when its trailing 6-month
        // window holds NO other recorded miss — and createCompletedSessions
        // can hand the pair random coverage with gaps inside that window
        // (draw: June covered, July gap → July + the open November are two
        // misses in November's window → run dead → zero holds). Covering
        // the ENTIRE grace window (months 6..1) makes that impossible by
        // construction: no month of the window can be a miss, whatever the
        // random draw does. Side effect: the pair lands silver (6-month
        // streak), not bronze — the demo contract pins holds > 0, not the
        // tier. Random coverage BEFORE month-6 is harmless: the miss desert
        // it creates only kills the earlier run; the walker restarts at the
        // first covered anchor and the window itself stays clean.
        $pairPlayer = $this->playerIds[0];

        foreach ([6, 5, 4, 3, 2, 1] as $i => $monthsBack) {
            $date = Carbon::now()->startOfMonth()->subMonths($monthsBack)->addDays(4)->setTime(18, 0);
            $gameId = (string) Str::uuid7();

            $games[] = $this->badgeCohortGameRow($gameId, $veteranGm['id'], $date, $system, 'Regulars Night '.($i + 1));
            $participants[] = $this->badgeCohortParticipantRow($gameId, $veteranGm['id'], $date, true);
            $participants[] = $this->badgeCohortParticipantRow($gameId, $pairPlayer, $date, false);
        }

        // ── Mentor (D190): five distinct first-session 5/5 reviewers ──
        // The session predates every other table this GM hosts, so it stays
        // each reviewer's first attended session with them no matter what
        // the random blocks selected.
        $mentorPlayers = array_slice($this->playerIds, 3, 5);
        $mentorDate = Carbon::now()->subDays(450)->setTime(18, 0);
        $mentorGameId = (string) Str::uuid7();
        $mentorProfileId = $this->gmProfileIds[$mentorGm['id']] ?? null;

        $games[] = $this->badgeCohortGameRow($mentorGameId, $mentorGm['id'], $mentorDate, $system, 'First Timers at the Table');
        $participants[] = $this->badgeCohortParticipantRow($mentorGameId, $mentorGm['id'], $mentorDate, true);

        foreach ($mentorPlayers as $mentorPlayer) {
            $participants[] = $this->badgeCohortParticipantRow($mentorGameId, $mentorPlayer, $mentorDate, false);

            if (is_string($mentorProfileId)) {
                $reviews[] = $this->badgeCohortReviewRow($mentorPlayer, $mentorProfileId, $mentorGameId, 5, $mentorDate->copy()->addDays(2));
            }
        }

        // ── Guild Linked (D209): one qualifying link, two negatives ──
        $guildLiveId = (string) Str::uuid7();
        $guildPausedId = (string) Str::uuid7();

        /** @var list<array<string, mixed>> $guilds */
        $guilds = [
            [
                'id' => $guildLiveId,
                'guild_id' => '900000000000000101',
                'name' => 'Roundup Demo Guild '.self::MARKER,
                'icon' => null,
                'owner_user_id' => $this->playerIds[1],
                'locale' => 'en',
                'paused' => false,
                'created_at' => now()->subDays(120),
                'updated_at' => now(),
            ],
            [
                'id' => $guildPausedId,
                'guild_id' => '900000000000000102',
                'name' => 'Roundup Demo Paused Guild '.self::MARKER,
                'icon' => null,
                'owner_user_id' => $this->playerIds[2],
                'locale' => 'en',
                'paused' => true,
                'created_at' => now()->subDays(120),
                'updated_at' => now(),
            ],
        ];

        $guildOrganizers = [
            // Qualifying: live guild, opt-in aged 45 days.
            $this->badgeCohortGuildOrganizerRow($guildLiveId, $eventGm['id'], now()->subDays(45)),
            // Negative: live guild, opt-in only 15 days old.
            $this->badgeCohortGuildOrganizerRow($guildLiveId, $mentorGm['id'], now()->subDays(15)),
            // Negative: aged opt-in, but the landlord paused the guild.
            $this->badgeCohortGuildOrganizerRow($guildPausedId, $veteranGm['id'], now()->subDays(60)),
        ];

        // ── Trusted Organizer (D206/D207): the closed-quarter pair ──
        $quarterStart = Carbon::now()->startOfQuarter()->subMonths(3)->startOfDay();
        $eventReviewers = [$this->playerIds[11], $this->playerIds[12], $this->playerIds[13], $this->playerIds[14]];
        /** @var list<array{gm: array{id: string, city: string}, silent: bool, reviewers: array{0: string, 1: string}}> $eventPlans */
        $eventPlans = [
            ['gm' => $eventGm, 'silent' => false, 'reviewers' => [$eventReviewers[0], $eventReviewers[1]]],
            ['gm' => $veteranGm, 'silent' => true, 'reviewers' => [$eventReviewers[2], $eventReviewers[3]]],
        ];

        foreach ($eventPlans as $planIndex => $plan) {
            $gm = $plan['gm'];
            $gmProfileId = $this->gmProfileIds[$gm['id']] ?? null;

            foreach ([10, 40, 70] as $offsetIndex => $offsetDays) {
                $startDate = $quarterStart->copy()->addDays($offsetDays);
                $eventId = (string) Str::uuid7();

                $events[] = $this->badgeCohortEventRow($eventId, $gm['id'], $startDate, 'completed', "Demo Table Night {$planIndex}.{$offsetIndex}");

                // The event-linked table: completed, resolution-stamped, and
                // carrying exactly two published reviews — 5 and 4 → avg 4.5.
                $tableDate = $startDate->copy()->setTime(18, 0);
                $gameId = (string) Str::uuid7();

                $games[] = $this->badgeCohortGameRow($gameId, $gm['id'], $tableDate, $system, "Event Table {$planIndex}.{$offsetIndex}", $eventId);
                $participants[] = $this->badgeCohortParticipantRow($gameId, $gm['id'], $tableDate, true);

                foreach ($plan['reviewers'] as $reviewerIndex => $reviewerId) {
                    $participants[] = $this->badgeCohortParticipantRow($gameId, $reviewerId, $tableDate, false);

                    if (is_string($gmProfileId)) {
                        $reviews[] = $this->badgeCohortReviewRow($reviewerId, $gmProfileId, $gameId, $reviewerIndex === 0 ? 5 : 4, $tableDate->copy()->addDays(2));
                    }
                }

                if ($planIndex === 0 && $offsetIndex === 0) {
                    $registrations[] = [
                        'id' => (string) Str::uuid7(),
                        'event_id' => $eventId,
                        'user_id' => $plan['reviewers'][0],
                        'status' => 'confirmed',
                        'payment_status' => 'paid',
                        'payment_id' => null,
                        'notes' => null,
                        'internal_notes' => null,
                        'confirmed_at' => $quarterStart->copy()->addDays(5),
                        'cancelled_at' => null,
                        'created_at' => $quarterStart->copy()->addDays(5),
                        'updated_at' => $quarterStart->copy()->addDays(5),
                    ];
                }
            }

            // The quarter's cancellation: announced for the qualifying
            // organizer, silent for the negative one (D207 disqualifier).
            $cancelledEventId = (string) Str::uuid7();
            $cancelledDate = $quarterStart->copy()->addDays(85);

            $events[] = $this->badgeCohortEventRow($cancelledEventId, $gm['id'], $cancelledDate, 'cancelled', "Demo Table Night {$planIndex}.C");

            if (! $plan['silent']) {
                $announcements[] = [
                    'id' => (string) Str::uuid7(),
                    'event_id' => $cancelledEventId,
                    'author_id' => $gm['id'],
                    'title' => json_encode(['en' => 'We had to cancel '.self::MARKER]),
                    'content' => json_encode(['en' => 'This demo event was cancelled with a public announcement. '.self::MARKER]),
                    'is_pinned' => false,
                    'is_published' => true,
                    'visibility' => 'all',
                    'created_at' => $cancelledDate->copy()->subDays(2),
                    'updated_at' => $cancelledDate->copy()->subDays(2),
                ];
            }
        }

        // Flush — events first (linked tables reference them via
        // games.event_id), then everything else leaf-last.
        $this->dryInsertMany('events', $events);
        $this->dryInsertMany('games', $games);
        $this->dryInsertMany('game_participants', $participants);
        $this->dryInsertMany('reviews', $reviews);
        $this->dryInsertMany('discord_guilds', $guilds);
        $this->dryInsertMany('discord_guild_organizers', $guildOrganizers);

        if ($announcements !== []) {
            $this->dryInsertMany('event_announcements', $announcements);
        }

        if ($registrations !== []) {
            $this->dryInsertMany('event_registrations', $registrations);
        }

        $this->info(sprintf(
            'Badge cohort fixtures: %d games, %d events, %d guild links, %d cohort reviews.',
            count($games),
            count($events),
            count($guildOrganizers),
            count($reviews),
        ));
    }

    /**
     * A completed, resolution-stamped board-game row for the badge-cohort
     * blocks: the shape every cohort fixture shares — a past session with
     * organizer-resolved attendance, a recap, and the [TEST] marker.
     *
     * @param  array{id: string, min: int}  $system
     * @return array<string, mixed>
     */
    private function badgeCohortGameRow(string $gameId, string $ownerId, Carbon $dateTime, array $system, string $title, ?string $eventId = null): array
    {
        $city = $this->userCityMap[$ownerId] ?? 'Berlin';
        $cityLocs = $this->locationsByCity[$city] ?? [];
        $locationId = $cityLocs !== [] ? $cityLocs[array_key_first($cityLocs)] : null;

        return [
            'id' => $gameId,
            'owner_id' => $ownerId,
            'campaign_id' => null,
            'game_system_id' => $system['id'],
            'event_id' => $eventId,
            'name' => json_encode(['en' => $title.' '.self::MARKER]),
            'description' => json_encode(['en' => 'Deterministic badge-cohort fixture session. '.self::MARKER]),
            'game_type' => GameType::BoardGame->value,
            'date_time' => $dateTime,
            'expected_duration' => 2.0,
            'location_id' => $locationId,
            'location' => $this->buildLocationJson($locationId),
            'status' => GameStatus::Completed->value,
            'visibility' => Visibility::Public->value,
            'experience_level' => ExperienceLevel::All->value,
            'min_players' => 2,
            'max_players' => max(4, $system['min']),
            'bench_mode' => false,
            'vibe_flags' => json_encode([]),
            'safety_rules' => json_encode([]),
            'language' => 'en',
            'attendance_resolved_at' => $dateTime->copy()->addDay(),
            'attendance_resolution_method' => 'manual',
            'created_at' => $dateTime->copy()->subDays(7),
            'updated_at' => $dateTime->copy()->addDay(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function badgeCohortParticipantRow(string $gameId, string $userId, Carbon $dateTime, bool $isOwner): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'game_id' => $gameId,
            'user_id' => $userId,
            'role' => $isOwner ? ParticipantRole::Owner->value : ParticipantRole::Player->value,
            'status' => ParticipantStatus::Approved->value,
            'attendance_status' => AttendanceStatus::Attended->value,
            'join_source' => 'application',
            'invitee_email' => null,
            'benched_at' => null,
            'waitlisted_at' => null,
            'created_at' => $dateTime->copy()->subDays(5),
            // Raw inserts bypass GameParticipantObserver::saving(); set it
            // explicitly like the completed-session batches above.
            'approved_at' => $dateTime->copy()->subDays(5),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function badgeCohortReviewRow(string $reviewerId, string $gmProfileId, string $gameId, int $rating, Carbon $createdAt): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'reviewable_type' => (new Game)->getMorphClass(),
            'reviewable_id' => $gameId,
            'reviewer_id' => $reviewerId,
            'gm_profile_id' => $gmProfileId,
            'rating' => $rating,
            'body' => 'Badge cohort fixture review. '.self::MARKER,
            'proficiency_tags' => json_encode([]),
            'status' => 'published',
            'reported_at' => null,
            'reported_by' => null,
            'reply' => null,
            'replied_at' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function badgeCohortGuildOrganizerRow(string $guildId, string $userId, Carbon $optedInAt): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'guild_id' => $guildId,
            'user_id' => $userId,
            'publish_enabled' => true,
            'opted_in_at' => $optedInAt,
            'created_at' => $optedInAt,
            'updated_at' => $optedInAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function badgeCohortEventRow(string $eventId, string $organizerId, Carbon $startDate, string $status, string $title): array
    {
        return [
            'id' => $eventId,
            'name' => json_encode(['en' => $title.' '.self::MARKER]),
            'slug' => Str::slug($title).'-'.Str::random(6),
            'description' => json_encode(['en' => 'Deterministic badge-cohort fixture event. '.self::MARKER]),
            'short_description' => json_encode(['en' => 'Badge cohort fixture event.']),
            'type' => 'game_day',
            'status' => $status,
            'city' => $this->userCityMap[$organizerId] ?? 'Berlin',
            'country' => 'DEU',
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->toDateString(),
            'max_participants' => 20,
            'individual_registration_fee' => 0,
            'contact_email' => $this->userEmailMap[$organizerId] ?? null,
            'is_public' => true,
            'is_featured' => false,
            'language' => 'en',
            'organizer_id' => $organizerId,
            'created_at' => $startDate->copy()->subDays(30),
            'updated_at' => $startDate,
        ];
    }

    // =========================================================================
    // SCHEDULED BOARD GAME SESSIONS
    // =========================================================================

    private function createScheduledBoardGameSessions(): void
    {
        $this->newLine();
        $this->info('Creating scheduled (future) board game sessions...');
        if ($this->boardGamePool === []) {
            $this->warn('No board game systems in pool. Skipping.');

            return;
        }

        $bar = $this->output->createProgressBar(count($this->gmInfo));
        $bar->setRedrawFrequency(50);
        $bar->start();

        $totalScheduled = 0;
        /** @var list<array<string, mixed>> $gameBatch */
        $gameBatch = [];
        /** @var list<array<string, mixed>> $participantBatch */
        $participantBatch = [];
        /** @var list<array<string, mixed>> $applicationBatch */
        $applicationBatch = [];

        foreach ($this->gmInfo as $gm) {
            $futureCount = random_int(1, 3);
            $city = $gm['city'];
            $cityLocs = $this->locationsByCity[$city] ?? [];

            for ($f = 0; $f < $futureCount; $f++) {
                $game = $this->boardGamePool[array_rand($this->boardGamePool)];

                $maxPlayers = random_int($game['min'], $game['max']);
                $minPlayers = max($game['min'], $maxPlayers - 2);
                $isBench = mt_rand() / mt_getrandmax() < 0.20;
                $locationId = $cityLocs[array_rand($cityLocs)] ?? null;

                // Visibility: same distribution as completed sessions
                $roll = mt_rand() / mt_getrandmax();
                $visibility = $roll < 0.25 ? Visibility::Public
                    : ($roll < 0.60 ? Visibility::Protected : Visibility::Private);

                $daysAhead = random_int(1, 30);
                $dateTime = Carbon::now(community_timezone())->addDays($daysAhead)->setTime(random_int(14, 20), random_int(0, 3) * 15)->setTimezone('UTC');

                $language = random_int(0, 2) > 0 ? 'de' : 'en';
                $gameId = (string) Str::uuid7();
                $suffixes = self::SESSION_SUFFIXES[$language];
                $suffix = $suffixes[array_rand($suffixes)];
                $descs = self::BOARD_DESCRIPTIONS[$language];

                // ~5% of scheduled sessions are cancelled
                $status = mt_rand() / mt_getrandmax() < 0.05
                    ? GameStatus::Canceled->value
                    : GameStatus::Scheduled->value;

                $gameBatch[] = [
                    'id' => $gameId,
                    'owner_id' => $gm['id'],
                    'campaign_id' => null,
                    'game_system_id' => $game['id'],
                    'name' => json_encode([$language => $game['name'].' '.$suffix.' '.self::MARKER]),
                    'description' => json_encode([$language => $descs[array_rand($descs)].' '.self::MARKER]),
                    'game_type' => GameType::BoardGame->value,
                    'date_time' => $dateTime,
                    'expected_duration' => round($game['dur'] / 60, 1),
                    'location_id' => $locationId,
                    'location' => $this->buildLocationJson($locationId),
                    'status' => $status,
                    'visibility' => $visibility->value,
                    'experience_level' => ExperienceLevel::All->value,
                    'min_players' => $minPlayers,
                    'max_players' => $maxPlayers,
                    'bench_mode' => $isBench,
                    'vibe_flags' => json_encode($this->randomVibes('board')),
                    'safety_rules' => json_encode([]),
                    'language' => $language,
                    'created_at' => now()->subDays(random_int(1, 7)),
                    'updated_at' => now(),
                ];

                // Select participants — fewer for scheduled sessions (people sign up over time)
                $playerCount = random_int(max(1, $minPlayers - 2), max(1, $maxPlayers - 1));
                $selected = $this->selectParticipants($gm['id'], $playerCount, $visibility->value);
                $joinSource = $this->joinSourceForVisibility($visibility->value);

                // GM as owner
                $gmJoinedAt = now()->subDays(random_int(1, 5));
                $participantBatch[] = [
                    'id' => (string) Str::uuid7(),
                    'game_id' => $gameId,
                    'user_id' => $gm['id'],
                    'role' => ParticipantRole::Owner->value,
                    'status' => ParticipantStatus::Approved->value,
                    'attendance_status' => null,
                    'join_source' => 'application',
                    'invitee_email' => null,
                    'benched_at' => null,
                    'waitlisted_at' => null,
                    'created_at' => $gmJoinedAt,
                    'approved_at' => $gmJoinedAt,
                ];

                // No application for GM — owners create the game, they don't apply to join

                foreach ($selected as $pid) {
                    // Players join over time — spread approved_at so the former-roster
                    // re-invite order (first-approved first, ParticipantService::
                    // formerRoster()) is demonstrable on this scheduled session.
                    $playerJoinedAt = now()->subDays(random_int(1, 14));
                    $participantBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pid,
                        'role' => ParticipantRole::Player->value,
                        'status' => ParticipantStatus::Approved->value,
                        'attendance_status' => null,
                        'join_source' => $joinSource,
                        'invitee_email' => $this->inviteeEmailForSource($pid, $joinSource),
                        'benched_at' => null,
                        'waitlisted_at' => null,
                        'created_at' => $playerJoinedAt,
                        'approved_at' => $playerJoinedAt,
                    ];

                    $applicationBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pid,
                        'status' => ParticipantStatus::Approved->value,
                        'message' => null,
                        'created_at' => now()->subDays(random_int(3, 10)),
                        'updated_at' => now()->subDays(random_int(1, 5)),
                    ];
                }

                // Add 1-3 pending applications (users waiting to be approved/rejected)
                $pendingCount = random_int(1, 3);
                $pendingPool = array_values(array_diff($this->playerIds, $selected, [$gm['id']]));
                $pendingKeys = $this->randomKeys($pendingPool, min($pendingCount, count($pendingPool)));
                $pendingMessages = [
                    'en' => ['Looking forward to joining!', 'First time player, excited!', 'Sounds like fun, count me in!', null, null],
                    'de' => ['Freue mich darauf!', 'Erstes Mal, bin gespannt!', 'Klingt toll, bin dabei!', null, null],
                ];
                foreach ($pendingKeys as $k) {
                    $pStatus = mt_rand() / mt_getrandmax() < 0.20 ? 'rejected' : 'pending';
                    $msgPool = $pendingMessages[$language];
                    $applicationBatch[] = [
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'user_id' => $pendingPool[(int) $k],
                        'status' => $pStatus,
                        'message' => $msgPool[array_rand($msgPool)],
                        'created_at' => now()->subDays(random_int(1, 5)),
                        'updated_at' => $pStatus === 'rejected' ? now()->subDays(random_int(0, 3)) : null,
                    ];
                }

                // Flush all batches — games before participants/applications for FK
                $needFlush = count($participantBatch) >= 500
                    || count($applicationBatch) >= 500
                    || count($gameBatch) >= 500;
                if ($needFlush) {
                    $this->dryInsertMany('games', $gameBatch);
                    $gameBatch = [];
                    $this->dryInsertMany('game_participants', $participantBatch);
                    $participantBatch = [];
                    if ($applicationBatch !== []) {
                        $this->dryInsertMany('game_applications', $applicationBatch);
                        $applicationBatch = [];
                    }
                }

                $totalScheduled++;

                // Track for short link creation (non-canceled public/protected only)
                if ($status !== GameStatus::Canceled->value && $visibility !== Visibility::Private) {
                    $this->scheduledBoardGames[] = ['game_id' => $gameId, 'owner_id' => $gm['id']];
                }
            }

            $bar->advance();
        }

        if ($gameBatch !== []) {
            $this->dryInsertMany('games', $gameBatch);
        }
        if ($participantBatch !== []) {
            $this->dryInsertMany('game_participants', $participantBatch);
        }
        if ($applicationBatch !== []) {
            $this->dryInsertMany('game_applications', $applicationBatch);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Created {$totalScheduled} scheduled board game sessions.");
    }

    // =========================================================================
    // USER PREFERENCES
    // =========================================================================

    private function seedUserPreferences(): void
    {
        $this->newLine();
        $this->info('Seeding user preferences...');

        $allSystemIds = array_merge($this->resolvedBoardIds, $this->resolvedTtrpgIds);
        if ($allSystemIds === []) {
            $this->warn('No game systems resolved. Skipping preferences.');

            return;
        }

        $validVibes = VibeFlag::values();
        $batchSystem = [];
        $batchVibe = [];
        $totalSystem = 0;
        $totalVibe = 0;

        // Seed for all users in batches of 500
        $chunks = array_chunk($this->allUserIds, 500);
        $bar = $this->output->createProgressBar(count($chunks));
        $bar->start();

        foreach ($chunks as $chunk) {
            $seenPairs = []; // dedup per chunk

            foreach ($chunk as $uid) {
                // 2-5 game system favorites, 0-1 avoids
                $favCount = random_int(2, 5);
                $favKeys = $this->randomKeys($allSystemIds, min($favCount, count($allSystemIds)));
                foreach ($favKeys as $k) {
                    $sid = $allSystemIds[$k];
                    $pairKey = $uid.':sys:'.$sid;
                    if (isset($seenPairs[$pairKey])) {
                        continue;
                    }
                    $seenPairs[$pairKey] = true;
                    $batchSystem[] = [
                        'user_id' => $uid,
                        'game_system_id' => $sid,
                        'preference_type' => 'favorite',
                    ];
                }

                // Maybe 1 avoid
                if (mt_rand() / mt_getrandmax() < 0.15) {
                    $avoidKey = array_rand($allSystemIds);
                    $sid = $allSystemIds[$avoidKey];
                    $pairKey = $uid.':sys:'.$sid;
                    if (! isset($seenPairs[$pairKey])) {
                        $seenPairs[$pairKey] = true;
                        $batchSystem[] = [
                            'user_id' => $uid,
                            'game_system_id' => $sid,
                            'preference_type' => 'avoid',
                        ];
                    }
                }

                // 3-6 vibe favorites, 0-2 avoids
                $vibeFavCount = random_int(3, 6);
                $vibeKeys = $this->randomKeys($validVibes, min($vibeFavCount, count($validVibes)));
                foreach ($vibeKeys as $k) {
                    $v = $validVibes[$k];
                    $pairKey = $uid.':vibe:'.$v;
                    if (isset($seenPairs[$pairKey])) {
                        continue;
                    }
                    $seenPairs[$pairKey] = true;
                    $batchVibe[] = [
                        'user_id' => $uid,
                        'vibe_preference_value' => $v,
                        'preference_type' => 'favorite',
                    ];
                }

                if (mt_rand() / mt_getrandmax() < 0.20) {
                    $avoidCount = random_int(1, 2);
                    $avoidKeys = $this->randomKeys($validVibes, min($avoidCount, count($validVibes)));
                    foreach ($avoidKeys as $k) {
                        $v = $validVibes[$k];
                        $pairKey = $uid.':vibe:'.$v;
                        if (! isset($seenPairs[$pairKey])) {
                            $seenPairs[$pairKey] = true;
                            $batchVibe[] = [
                                'user_id' => $uid,
                                'vibe_preference_value' => $v,
                                'preference_type' => 'avoid',
                            ];
                        }
                    }
                }
            }

            if ($batchSystem !== []) {
                $this->dryInsertMany('user_game_system_preferences', $batchSystem);
                $totalSystem += count($batchSystem);
                $batchSystem = [];
            }
            if ($batchVibe !== []) {
                $this->dryInsertMany('user_vibe_preferences', $batchVibe);
                $totalVibe += count($batchVibe);
                $batchVibe = [];
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info("Seeded {$totalSystem} game system preferences and {$totalVibe} vibe preferences.");
    }

    // =========================================================================
    // GM SOCIAL LINKS
    // =========================================================================

    private function seedGmSocialLinks(): void
    {
        $this->newLine();
        $this->info('Seeding GM social links...');

        // Platforms from config — only use platforms that exist and don't require instance
        $platforms = config('platforms', []);
        $availablePlatforms = array_filter(is_array($platforms) ? $platforms : [], fn ($p) => is_array($p) && ($p['instance_required'] ?? null) !== true);
        $platformKeys = array_keys($availablePlatforms);

        if ($platformKeys === []) {
            $this->warn('No platforms configured. Skipping GM social links.');

            return;
        }

        $batch = [];
        $bar = $this->output->createProgressBar(count($this->gmInfo));
        $bar->start();

        foreach ($this->gmInfo as $gm) {
            $linkCount = random_int(1, min(3, count($platformKeys)));
            $keys = $this->randomKeys($platformKeys, $linkCount);
            $seenPlatforms = []; // Dedup per GM to avoid unique constraint violation

            foreach ($keys as $k) {
                $platform = $platformKeys[(int) $k];
                if (isset($seenPlatforms[$platform])) {
                    continue;
                }
                $seenPlatforms[$platform] = true;
                $handleLen = random_int(4, 20);
                $handle = strtolower(Str::random($handleLen));

                // Generate URL from config template
                $urlTemplate = is_string($availablePlatforms[$platform]['url_template'] ?? null) ? $availablePlatforms[$platform]['url_template'] : null;
                $url = $urlTemplate !== null && $urlTemplate !== '' ? str_replace('{handle}', $handle, $urlTemplate) : null;

                $batch[] = [
                    'id' => (string) Str::uuid7(),
                    'user_id' => $gm['id'],
                    'platform' => $platform,
                    'handle' => $handle,
                    'instance' => null,
                    'url' => $url,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (count($batch) >= 500) {
                $this->dryInsertMany('gm_social_links', $batch);
                $batch = [];
            }

            $bar->advance();
        }

        if ($batch !== []) {
            $this->dryInsertMany('gm_social_links', $batch);
        }

        $bar->finish();
        $this->newLine();
        $this->info('Seeded GM social links.');
    }

    // =========================================================================
    // CAMPAIGN DEPTH
    // =========================================================================

    /**
     * Text for goals, character changes, journal entries and bulletins, by
     * language. A Game Master is "Game Master" in both languages (K001).
     *
     * @var array<string, array<string, list<string>>>
     */
    private const CAMPAIGN_TEXT = [
        'goal' => [
            'en' => [
                'Find out who is behind the attacks', 'Recover the stolen ledger', "Earn the council's trust",
                'Lift the curse on the mill', 'Escort the caravan to the pass', 'Uncover the traitor at court',
                'Keep the tavern through the winter', 'Map the flooded mines', 'Pay off the debt to the guild',
                'Bring the heir home alive',
            ],
            'de' => [
                'Herausfinden, wer hinter den Angriffen steckt', 'Das gestohlene Kontobuch zurückholen', 'Das Vertrauen des Rates gewinnen',
                'Den Fluch über der Mühle brechen', 'Die Karawane bis zum Pass begleiten', 'Den Verräter am Hof entlarven',
                'Die Taverne über den Winter retten', 'Die überfluteten Minen kartieren', 'Die Schulden bei der Gilde begleichen',
                'Den Erben lebend nach Hause bringen',
            ],
        ],
        'progression' => [
            'en' => ['Reached level 4', 'Took the Sharpshooter feat', 'Learned a new cantrip', 'Unlocked the second stance'],
            'de' => ['Stufe 4 erreicht', 'Feat Scharfschütze gewählt', 'Neuen Zaubertrick gelernt', 'Zweite Haltung freigeschaltet'],
        ],
        'item' => [
            'en' => ['+1 vial of antitoxin', '−1 shortbow (broken)', '+1 map of the marshes', '+120 copper pieces', '+1 signet ring of the guild'],
            'de' => ['+1 Giftgift-Fläschchen', '−1 Kurzbogen (zerbrochen)', '+1 Karte der Sümpfe', '+120 Kupfermünzen', '+1 Siegelring der Gilde'],
        ],
        'condition' => [
            'en' => ['Poisoned until the next long rest', 'Cursed: cannot speak of the mine', 'Recovered: no longer exhausted', 'Branded: recognised by the cult on sight'],
            'de' => ['Vergiftet bis zur nächsten langen Rast', 'Verflucht: kann von der Mine nicht sprechen', 'Erholt: nicht mehr erschöpft', 'Gezeichnet: wird vom Kult auf den Blick erkannt'],
        ],
        'note' => [
            'en' => ['Now owes the ferryman a favour', "Rivals with the innkeeper's son", 'Knows the password to the cellar', 'Adopted the stray dog from the market'],
            'de' => ['Schuldet dem Fährmann einen Gefallen', 'Rivale des Sohns des Wirts', 'Kennt das Passwort zum Keller', 'Hat den Streuner vom Markt aufgenommen'],
        ],
        'in_character' => [
            'en' => [
                '"We ride at dawn — and this time nobody touches the shrine." — Serah',
                '"The ledger was in the mill all along. I owe you a drink." — Barnaby',
                '"I did not sign up for a swamp. I signed up for a heist." — Odji',
                '"If the council will not help, the tavern will." — Mara',
            ],
            'de' => [
                '„Wir reiten im Morgengrauen — und diesmal fasst niemand den Schrein an." — Serah',
                '„Das Kontobuch war die ganze Zeit in der Mühle. Ich schulde Dir einen Drink." — Barnaby',
                '„Ich habe mich für einen Coup angemeldet, nicht für einen Sumpf." — Odji',
                '„Wenn der Rat nicht hilft, hilft eben die Taverne." — Mara',
            ],
        ],
        'prep_note' => [
            'en' => [
                'Next game: the flood map, three tokens per player, and the letter from the council at hand.',
                'Prep still open: voices for the two ferrymen; reread the grapple rules.',
                'The cult needs a name before anyone asks. Two sessions left in this arc.',
                'Bring the older map. The players will recognise the river and I want that moment.',
            ],
            'de' => [
                'Nächste Runde: die Karte des Hochwassers, drei Marker pro Person und der Brief des Rates griffbereit.',
                'Noch offen: Stimmen für die beiden Fährleute; Ringen-Regeln nachlesen.',
                'Der Kult braucht einen Namen, bevor jemand fragt. Noch zwei Runden in diesem Handlungsbogen.',
                'Die alte Karte mitbringen. Die Spieler erkennen den Fluss wieder, und ich will diesen Moment.',
            ],
        ],
        'bulletin' => [
            'en' => [
                'Table 2 upstairs — bring a d20 set if you have one.',
                'The entrance is the blue door by the bakery; ring twice.',
                'Newcomers: we teach the first game from scratch.',
                'Running fifteen minutes late — the table is reserved, just ask for us.',
            ],
            'de' => [
                'Tisch 2 oben — bring einen W20-Satz mit, wenn Du einen hast.',
                'Der Eingang ist die blaue Tür neben der Bäckerei; zweimal klingeln.',
                'Neueinsteiger: Das erste Spiel erklären wir von Null an.',
                'Ich bin fünfzehn Minuten zu spät — der Tisch ist reserviert, frag einfach nach uns.',
            ],
        ],
        'epilogue' => [
            'en' => [
                'Thanks for a great evening — the last round was one for the books.',
                'The final score is in the album; add yours if you took a picture.',
                'Same table, same game in a month? Reply here.',
            ],
            'de' => [
                'Danke für den schönen Abend — die letzte Runde war großes Kino.',
                'Der Endstand steht im Album; tragt Euren ein, wenn Ihr ein Foto habt.', 'Same table, same game in a month? Reply here.',
            ],
        ],
    ];

    /**
     * What makes a campaign worth opening: a longer past for a few completed
     * campaigns, a charter the table signed, goals, character changes, journal
     * entries in more voices than recaps, and bulletins on games. Until
     * 2026-12-06 the seeder wrote recaps and nothing else here, so the Journal
     * tab was thin and the Chartered and Campaign Compleat badges could never
     * appear in a demo.
     */
    private function enrichCampaigns(): void
    {
        $this->newLine();
        $this->info('Writing charters, goals, character changes and bulletins...');

        if ($this->dryRun) {
            return;
        }

        $this->extendCompletedCampaigns();
        $this->writeCharters();
        $this->writeGoals();
        $this->writeCharacterChanges();
        $this->writeJournalEntries();
        $this->writeBulletins();
    }

    /**
     * The demo's campaigns and what hangs off them, as plain rows.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, list<array<string, mixed>>>, 2: array<string, list<array<string, mixed>>>}
     */
    private function demoCampaignBook(): array
    {
        $organizers = array_column($this->gmInfo, 'id');
        $campaigns = DB::table('campaigns')->whereIn('owner_id', $organizers)->orderBy('created_at')->get()->map(fn (object $row): array => self::rowOf($row))->all();
        $campaignIds = array_map(fn (array $campaign): string => self::rowText($campaign, 'id'), $campaigns);

        if ($campaignIds === []) {
            return [[], [], []];
        }

        $games = DB::table('games')->whereIn('campaign_id', $campaignIds)->orderBy('date_time')->get()->map(fn (object $row): array => self::rowOf($row));
        $players = DB::table('campaign_participants')->whereIn('campaign_id', $campaignIds)->where('status', 'approved')->get()->map(fn (object $row): array => self::rowOf($row));

        return [$campaigns, self::rowsByCampaign($games), self::rowsByCampaign($players)];
    }

    /**
     * Rows grouped by the campaign they belong to, in date order.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private static function rowsByCampaign(Collection $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $grouped[self::rowText($row, 'campaign_id')][] = $row;
        }

        return $grouped;
    }

    /**
     * A row read through the query builder, as a plain array.
     *
     * @return array<string, mixed>
     */
    private static function rowOf(object $row): array
    {
        /** @var array<string, mixed> $array */
        $array = (array) $row;

        return $array;
    }

    /**
     * A column of a row read as a plain array. The query builder returns
     * untyped values; this is the one place they become strings (the driver
     * sends every bound value as a string anyway).
     *
     * @param  array<string, mixed>  $row
     */
    private static function rowColumn(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        throw new \InvalidArgumentException("Column {$key} of a demo row is not a scalar.");
    }

    /**
     * A column every row of its table carries.
     *
     * @param  array<string, mixed>  $row
     */
    private static function rowText(array $row, string $key): string
    {
        return self::rowColumn($row, $key) ?? throw new \InvalidArgumentException("Column {$key} is missing from a demo row.");
    }

    /**
     * Ids plucked from models or rows, which arrive untyped, as strings.
     *
     * @param  iterable<mixed>  $ids
     * @return list<string>
     */
    private static function stringIds(iterable $ids): array
    {
        $strings = [];

        foreach ($ids as $id) {
            if (is_string($id) || is_int($id)) {
                $strings[] = (string) $id;
            }
        }

        return $strings;
    }

    /**
     * The completed games among a campaign's rows.
     *
     * @param  array<int, array<string, mixed>>  $games
     * @return list<array<string, mixed>>
     */
    private static function completedAmong(array $games): array
    {
        return array_values(array_filter($games, fn (array $game): bool => self::rowColumn($game, 'status') === GameStatus::Completed->value));
    }

    /**
     * Give a few completed role-playing campaigns a longer past. The campaign
     * generator gives a campaign one to three completed games; Campaign
     * Compleat reads a completed campaign with six completed games of which
     * 80% carry a recap. For one campaign per fifty organizers, the earliest
     * completed game becomes the template for earlier games — same table,
     * same place, a week apart, each with its recap.
     */
    private function extendCompletedCampaigns(): void
    {
        [$campaigns, $games] = $this->demoCampaignBook();

        $completed = array_values(array_filter($campaigns, fn (array $campaign): bool => self::rowColumn($campaign, 'status') === CampaignStatus::Completed->value && self::rowColumn($campaign, 'game_type') !== GameType::Gathering->value));
        // Only a campaign that already has a completed game can stand as the
        // template for earlier ones. Skipped after the pick instead, an empty
        // campaign used up the single pick and left the demo with no campaign
        // able to reach Campaign Compleat, about one seed in 400 (found
        // 2026-12-17; DemoSeedBadgesTest asserts exactly one).
        $completed = array_values(array_filter(
            $completed,
            fn (array $campaign): bool => self::completedAmong($games[self::rowText($campaign, 'id')] ?? []) !== [],
        ));
        shuffle($completed);

        $added = 0;

        foreach (array_slice($completed, 0, max(1, (int) (count($this->gmInfo) / 50))) as $campaign) {
            $completedGames = self::completedAmong($games[self::rowText($campaign, 'id')] ?? []);
            $template = $completedGames[0];
            $participants = DB::table('game_participants')->where('game_id', self::rowText($template, 'id'))->get()->map(fn (object $row): array => self::rowOf($row))->all();
            $pivots = DB::table('game_game_system')->where('game_id', self::rowText($template, 'id'))->get()->map(fn (object $row): array => self::rowOf($row))->all();
            $language = self::rowColumn($campaign, 'language') ?? 'en';
            $date = Carbon::parse(self::rowText($template, 'date_time'));

            $gameBatch = [];
            $participantBatch = [];
            $recapBatch = [];
            $pivotBatch = [];

            for ($count = count($completedGames); $count < 6; $count++) {
                $date = $date->copy()->subDays(7);
                $gameId = (string) Str::uuid7();
                $label = $language === 'de' ? "Frühe Runde {$count}" : "Early game {$count}";

                unset($template['id']);
                $gameBatch[] = [
                    ...$template,
                    'id' => $gameId,
                    'name' => json_encode([$language => $label.' '.self::MARKER]),
                    'description' => json_encode([$language => ($language === 'de' ? "Frühe Runde {$count} der Kampagne." : "Early game {$count} of the campaign.").' '.self::MARKER]),
                    'date_time' => $date,
                    'created_at' => $date->copy()->subDays(7),
                    'updated_at' => $date,
                ];

                foreach ($participants as $participant) {
                    unset($participant['id']);
                    $participantBatch[] = [
                        ...$participant,
                        'id' => (string) Str::uuid7(),
                        'game_id' => $gameId,
                        'attendance_status' => $participant['role'] === ParticipantRole::Owner->value ? null : AttendanceStatus::Attended->value,
                        'created_at' => $date->copy()->subDays(7),
                        'approved_at' => $date->copy()->subDays(7),
                    ];
                }

                foreach ($pivots as $pivot) {
                    $pivotBatch[] = [...$pivot, 'game_id' => $gameId];
                }

                $recapBatch[] = [
                    'id' => (string) Str::uuid7(),
                    'campaign_id' => $campaign['id'],
                    'game_id' => $gameId,
                    'author_user_id' => $campaign['owner_id'],
                    'author_participant_id' => null,
                    'kind' => 'recap',
                    'visibility' => 'players',
                    'body' => self::RECAPS[$language][array_rand(self::RECAPS[$language])].' '.self::MARKER,
                    'created_at' => $date->copy()->addDay(),
                    'updated_at' => $date->copy()->addDay(),
                ];
                $added++;
            }

            $this->dryInsertMany('games', $gameBatch);
            $this->dryInsertMany('game_participants', $participantBatch);
            $this->dryInsertMany('campaign_journal_entries', $recapBatch);
            $this->dryInsertMany('game_game_system', $pivotBatch);
        }

        $this->info("Gave {$added} earlier games to completed campaigns.");
    }

    /**
     * A charter for a share of the role-playing campaigns with a table to
     * sign it. The content starts from what the charter form offers every
     * host (CharterContent::quickStart) and fills in what the demo can
     * honestly say: the campaign's own pitch, its place and cadence, and the
     * table's agreements. It is validated with the charter's own rules
     * before it is written.
     *
     * The Game Master's countersignature is written only where every approved
     * player has signed — the rule CharterSigningService enforces.
     */
    private function writeCharters(): void
    {
        [$campaigns, $games, $players] = $this->demoCampaignBook();

        $eligible = array_filter($campaigns, function (array $campaign) use ($games, $players): bool {
            $campaignId = self::rowText($campaign, 'id');

            return self::rowColumn($campaign, 'game_type') !== GameType::Gathering->value
                && count($players[$campaignId] ?? []) >= 3
                && self::completedAmong($games[$campaignId] ?? []) !== [];
        });

        $surveys = [];
        $versions = [];
        $confirmations = [];
        $written = 0;

        foreach ($eligible as $campaign) {
            if (mt_rand() / mt_getrandmax() >= 0.45) {
                continue;
            }

            $language = self::rowColumn($campaign, 'language') ?? 'en';
            $campaignId = self::rowText($campaign, 'id');
            // A model over the raw row: the charter's quick start reads the
            // campaign's own fields and its game systems.
            $model = (new Campaign)->setRawAttributes($campaign, true);
            $content = $this->charterContent($model, $language);
            $validator = Validator::make($content, CharterContent::rules());

            if ($validator->fails()) {
                throw new \RuntimeException('The demo charter for campaign '.$campaignId.' is not valid: '.implode(' ', $validator->errors()->all()));
            }

            $surveyId = (string) Str::uuid7();
            $versionId = (string) Str::uuid7();
            $campaignName = $model->getTranslation('name', $language, false);
            $name = is_string($campaignName) ? trim($campaignName) : '';
            $publishedAt = Carbon::parse(self::rowText($campaign, 'created_at'))->addDays(2);

            $surveys[] = [
                'id' => $surveyId,
                'gm_profile_id' => null,
                'campaign_id' => $campaignId,
                'title' => ($language === 'de' ? 'Kampagnen-Charta' : 'Campaign charter').' — '.str_replace(' '.self::MARKER, '', $name),
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE),
                'uuid' => (string) Str::uuid(),
                'status' => 'active',
                'current_version' => 1,
                'created_at' => $publishedAt,
                'updated_at' => $publishedAt,
            ];

            $versions[] = [
                'id' => $versionId,
                'session_zero_survey_id' => $surveyId,
                'version_number' => 1,
                'content' => json_encode($content, JSON_UNESCAPED_UNICODE),
                'content_schema' => 1,
                'changelog' => null,
                'is_material' => false,
                'published_at' => $publishedAt,
                'created_at' => $publishedAt,
                'updated_at' => $publishedAt,
            ];

            // One campaign in eight is still out for agreement: one player
            // has not signed again, so there is no countersignature yet.
            $playerRows = array_values(array_filter($players[$campaignId], fn (array $player): bool => $player['role'] !== ParticipantRole::Owner->value));
            $unsignedIndex = count($playerRows) > 1 && mt_rand() / mt_getrandmax() < 0.125 ? array_rand($playerRows) : null;
            $attestations = json_encode(array_fill_keys(['read_attestation', 'safety', 'policies', 'ai_tools', 'logistics'], true));

            foreach ($playerRows as $index => $player) {
                $signed = $index !== $unsignedIndex;

                $confirmations[] = [
                    'id' => (string) Str::uuid7(),
                    'session_zero_survey_id' => $surveyId,
                    'session_zero_survey_version_id' => $versionId,
                    'user_id' => $player['user_id'],
                    'role' => 'participant',
                    'status' => $signed ? 'signed' : 'pending_reagreement',
                    'attestations' => $signed ? $attestations : null,
                    'private_answers' => null,
                    'confirmed_at' => $signed ? $publishedAt->copy()->addHours(random_int(2, 96)) : null,
                ];
            }

            if ($unsignedIndex === null) {
                $confirmations[] = [
                    'id' => (string) Str::uuid7(),
                    'session_zero_survey_id' => $surveyId,
                    'session_zero_survey_version_id' => $versionId,
                    'user_id' => self::rowText($campaign, 'owner_id'),
                    'role' => 'gm',
                    'status' => 'signed',
                    'attestations' => $attestations,
                    'private_answers' => null,
                    'confirmed_at' => $publishedAt->copy()->addDays(5),
                ];
                $this->fullySignedCharters[] = $surveyId;
            }

            $this->charterSamples[] = ['charter_id' => $surveyId, 'campaign_id' => $campaignId, 'user_id' => self::rowText($playerRows[0], 'user_id')];
            $written++;
        }

        $this->dryInsertMany('session_zero_surveys', $surveys);
        $this->dryInsertMany('session_zero_survey_versions', $versions);
        $this->dryInsertMany('session_zero_confirmations', $confirmations);

        $this->info('Wrote '.$written.' charters, '.count($this->fullySignedCharters).' of them countersigned.');
    }

    /**
     * The charter of one demo campaign, in its language.
     *
     * @return array<string, mixed>
     */
    private function charterContent(Campaign $campaign, string $language): array
    {
        $german = $language === 'de';
        $content = CharterContent::quickStart($campaign)->toArray();

        /** @var array{overview: array<string, mixed>, boundaries: array<string, mixed>, safety: array<string, mixed>, policies: array<string, mixed>, ai_tools: array<string, mixed>, logistics: array<string, mixed>, character: array<string, mixed>} $sections */
        $sections = array_intersect_key($content, array_flip(['overview', 'boundaries', 'safety', 'policies', 'ai_tools', 'logistics', 'character']));

        // The model is built over a raw row here, so its values are strings.
        $rawDescription = $campaign->getTranslation('description', $language, false);
        $description = is_string($rawDescription) ? trim(str_replace(self::MARKER, '', strip_tags($rawDescription))) : '';
        $duration = $campaign->session_duration + 0.0;

        $content['overview'] = [
            ...$sections['overview'],
            'pitch' => ($german ? 'Eine Kampagne mit fester Gruppe. ' : 'A campaign with a fixed table. ').$description,
            'system_notes' => $campaign->gameSystems->first()?->getTranslation('name', $language, false) ?? null,
            'themes' => $german ? ['mystery', 'found_family'] : ['intrigue', 'survival'],
            'expected_shape' => $campaign->status === CampaignStatus::Completed ? 'short_arc' : 'ongoing',
            'table_size' => min(12, max(2, (int) $campaign->max_players)),
            'may_add_players' => $campaign->status === CampaignStatus::Active,
        ];

        $content['boundaries'] = [
            ...$sections['boundaries'],
            'lines_categories' => ['harm_to_children', 'sexual_content'],
            'veils_categories' => ['phobias', 'animal_harm'],
            'veils_text' => $german ? 'Folter und detaillierte Verletzungen bleiben außen vor.' : 'Torture and detailed injuries happen off-screen.',
            'intro_note' => $german
                ? 'Du kannst Deine privaten Antworten jederzeit ändern; nur der Game Master liest sie.'
                : 'Edit your private answers any time; only the Game Master reads them.',
        ];

        $content['safety'] = [
            ...$sections['safety'],
            'tools' => ['session-zero', 'lines-and-veils', 'x-card', 'open-door', 'breaks', 'stars-and-wishes'],
            'signal_how' => $german
                ? 'Tippe auf die X-Card — die Szene stoppt, ohne dass Du Dich erklären musst.'
                : 'Tap the X-Card — the scene stops, no explanation needed.',
            'revisit' => 'end_of_arc',
        ];

        $content['policies'] = [
            ...$sections['policies'],
            'pvp' => 'limited',
            'character_death' => 'possible',
            'advancement' => 'milestone',
            'homebrew' => 'gm_approval',
            'etiquette' => ['phones_away', 'respect_time'],
            'etiquette_text' => $german
                ? 'Regelfragen während der Szene sind okay; Nachschlagen wartet bis zur Pause.'
                : 'Rules questions mid-scene are fine; lookups wait for a break.',
        ];

        $content['ai_tools'] = [
            ...$sections['ai_tools'],
            'custom_clause' => $german
                ? 'Zusammenfassungen dürfen nur mit KI geschrieben werden, wenn alle am Tisch vorher zugestimmt haben.'
                : 'Summaries may be written with AI only if everyone at the table has agreed beforehand.',
        ];

        $venue = $campaign->location_id !== null ? Location::query()->whereKey($campaign->location_id)->first() : null;
        $venueType = $venue?->venue_type;

        $content['logistics'] = [
            ...$sections['logistics'],
            'venue_mode' => $venue !== null ? 'location' : 'rotate',
            'location_id' => $venue?->id,
            'venue_access_notes' => $venue?->address,
            'food_drink' => match (true) {
                $venueType === VenueType::Cafe, $venueType === VenueType::Bar => 'venue_rules',
                $venueType === VenueType::CommunityCenter => 'snack_rotation',
                default => 'byo',
            },
            'cadence' => match ($campaign->recurrence) {
                'weekly' => 'weekly',
                'bi-weekly' => 'biweekly',
                'monthly' => 'monthly',
                default => 'irregular',
            },
            'session_length' => $duration <= 2 ? '2h' : ($duration <= 3 ? '3h' : ($duration <= 4 ? '4h' : 'other')),
            'session_length_other' => $duration > 4 ? ($german ? 'etwa '.rtrim(rtrim(number_format($duration, 1), '0'), '.').' Stunden' : 'about '.rtrim(rtrim(number_format($duration, 1), '0'), '.').' hours') : '',
            'attendance_note' => $german
                ? 'Sag der Gruppe im Thread Bescheid, wenn Du nicht kommen kannst.'
                : 'Tell the table in the thread if you cannot make it.',
            'max_missed_sessions' => 3,
            'absence_notice' => '24h',
            'missing_player' => 'pc_as_npc',
            'comms' => $venueType === VenueType::Flgs ? ['platform', 'discord'] : ['platform'],
            'comms_other' => '',
        ];

        $content['character'] = [
            ...$sections['character'],
            'build_constraints' => $german ? 'Point Buy oder Standardarray; keine bösen Charaktere.' : 'Point buy or standard array; no evil characters.',
            'backstory_requested' => true,
            'backstory_guidance' => $german
                ? 'Ein Absatz: warum der Charakter dabei ist und was er von der Gruppe will.'
                : 'One paragraph: why the character is here and what they want from the group.',
        ];

        return CharterContent::fromArray($content)->toArray();
    }

    /**
     * One to three goals per campaign that has played, with the status the
     * campaign's own state implies: achieved at a game for a completed
     * campaign, planned or under way for an active one.
     */
    private function writeGoals(): void
    {
        [$campaigns, $games] = $this->demoCampaignBook();
        $rows = [];

        foreach ($campaigns as $campaign) {
            $completedGames = self::completedAmong($games[self::rowText($campaign, 'id')] ?? []);

            if ($completedGames === [] || self::rowColumn($campaign, 'status') === CampaignStatus::Cancelled->value) {
                continue;
            }

            $language = is_string($campaign['language'] ?? null) ? $campaign['language'] : 'en';
            $titles = self::CAMPAIGN_TEXT['goal'][$language];
            $keys = $this->randomKeys($titles, random_int(1, 3));

            foreach ($keys as $sort => $key) {
                $settled = $campaign['status'] === 'completed';
                $failed = $settled && $sort === count($keys) - 1 && count($keys) > 1;

                $rows[] = [
                    'id' => (string) Str::uuid7(),
                    'campaign_id' => $campaign['id'],
                    'title' => $titles[$key],
                    'description' => null,
                    'status' => $failed ? 'failed' : ($settled ? 'achieved' : ($sort === 0 ? 'active' : 'planned')),
                    'status_changed_at_game_id' => $settled ? $completedGames[min($sort, count($completedGames) - 1)]['id'] : null,
                    'sort' => $sort + 1,
                    'created_at' => Carbon::parse(self::rowText($campaign, 'created_at')),
                    'updated_at' => now(),
                ];
            }
        }

        $this->dryInsertMany('campaign_goals', $rows);
        $this->info('Wrote '.count($rows).' campaign goals.');
    }

    /**
     * What the games changed for the characters: a level, an item, a
     * condition or a note, on a completed campaign game, for a player of it.
     */
    private function writeCharacterChanges(): void
    {
        [, $games, $players] = $this->demoCampaignBook();
        $candidates = [];

        foreach ($games as $campaignId => $campaignGames) {
            foreach ($campaignGames as $game) {
                if (self::rowColumn($game, 'status') === GameStatus::Completed->value && ($players[$campaignId] ?? []) !== []) {
                    $candidates[] = [$campaignId, $game];
                }
            }
        }

        shuffle($candidates);
        $rows = [];
        $types = ['progression', 'item', 'condition', 'note'];

        foreach (array_slice($candidates, 0, 400) as [$campaignId, $game]) {
            $campaignPlayers = $players[$campaignId];
            $language = self::rowColumn($game, 'language') ?? 'en';
            $changedAt = Carbon::parse(self::rowText($game, 'date_time'))->addDay();

            for ($change = 0, $many = random_int(1, 2); $change < $many; $change++) {
                $type = $types[array_rand($types)];
                $text = self::CAMPAIGN_TEXT[$type][$language];
                $participant = $campaignPlayers[array_rand($campaignPlayers)];

                $rows[] = [
                    'id' => (string) Str::uuid7(),
                    'campaign_id' => $campaignId,
                    'participant_id' => $participant['id'],
                    'game_id' => $game['id'],
                    'change_type' => $type,
                    'delta' => $text[array_rand($text)].' '.self::MARKER,
                    'created_at' => $changedAt,
                    'updated_at' => $changedAt,
                ];
            }
        }

        $this->dryInsertMany('character_state_changes', $rows);
        $this->info('Wrote '.count($rows).' character changes.');
    }

    /**
     * The journal in more voices than the host's recaps: a line a character
     * said, visible to the table, and a preparation note only Game Masters
     * read.
     */
    private function writeJournalEntries(): void
    {
        [$campaigns, $games, $players] = $this->demoCampaignBook();
        $rows = [];

        foreach ($campaigns as $campaign) {
            $completedGames = self::completedAmong($games[self::rowText($campaign, 'id')] ?? []);

            if ($completedGames === [] || mt_rand() / mt_getrandmax() >= 0.5) {
                continue;
            }

            $language = self::rowColumn($campaign, 'language') ?? 'en';
            $campaignPlayers = $players[self::rowText($campaign, 'id')] ?? [];
            $nonOwners = array_values(array_filter($campaignPlayers, fn (array $player): bool => $player['role'] !== ParticipantRole::Owner->value));
            $owner = array_values(array_filter($campaignPlayers, fn (array $player): bool => $player['role'] === ParticipantRole::Owner->value))[0] ?? null;
            $game = $completedGames[array_rand($completedGames)];
            $after = Carbon::parse(self::rowText($game, 'date_time'))->addHours(random_int(2, 30));

            if ($nonOwners !== []) {
                $speaker = $nonOwners[array_rand($nonOwners)];
                $rows[] = [
                    'id' => (string) Str::uuid7(),
                    'campaign_id' => $campaign['id'],
                    'game_id' => $game['id'],
                    'author_user_id' => $speaker['user_id'],
                    'author_participant_id' => $speaker['id'],
                    'kind' => 'in_character',
                    'visibility' => 'players',
                    'body' => self::CAMPAIGN_TEXT['in_character'][$language][array_rand(self::CAMPAIGN_TEXT['in_character'][$language])].' '.self::MARKER,
                    'created_at' => $after,
                    'updated_at' => $after,
                ];
            }

            if ($owner !== null) {
                $notes = self::CAMPAIGN_TEXT['prep_note'][$language];
                $rows[] = [
                    'id' => (string) Str::uuid7(),
                    'campaign_id' => $campaign['id'],
                    'game_id' => $game['id'],
                    'author_user_id' => $owner['user_id'],
                    'author_participant_id' => $owner['id'],
                    'kind' => 'prep_note',
                    'visibility' => 'gms',
                    'body' => $notes[array_rand($notes)].' '.self::MARKER,
                    'created_at' => $after->copy()->addHour(),
                    'updated_at' => $after->copy()->addHour(),
                ];
            }
        }

        $this->dryInsertMany('campaign_journal_entries', $rows);
        $this->info('Wrote '.count($rows).' journal entries in more voices.');
    }

    /**
     * Bulletins where the board allows them: the host's pinned note on a
     * scheduled game, and an epilogue by the host or a player on a finished
     * one-shot. Nothing on a campaign game that is over — the journal is
     * the record there.
     */
    private function writeBulletins(): void
    {
        $rows = [];
        $scheduled = $this->scheduledBoardGames;
        shuffle($scheduled);

        $sample = array_slice($scheduled, 0, 200);
        $languages = DB::table('games')->whereIn('id', array_column($sample, 'game_id'))->pluck('language', 'id')->all();
        $players = $this->playersByGame(array_column($sample, 'game_id'));

        foreach ($sample as $game) {
            $recipients = $players[$game['game_id']] ?? [];

            if ($recipients === [] || mt_rand() / mt_getrandmax() >= 0.30) {
                continue;
            }

            $language = is_string($languages[$game['game_id']] ?? null) ? $languages[$game['game_id']] : 'en';
            $bulletinId = (string) Str::uuid7();
            $text = self::CAMPAIGN_TEXT['bulletin'][$language];

            $rows[] = [
                'id' => $bulletinId,
                'game_id' => $game['game_id'],
                'user_id' => $game['owner_id'],
                'content' => $text[array_rand($text)].' '.self::MARKER,
                'expires_at' => null,
                'is_pinned' => true,
                'created_at' => now()->subDays(random_int(0, 5)),
                'updated_at' => now()->subDays(random_int(0, 5)),
            ];
            $this->bulletinSamples[] = ['game_id' => $game['game_id'], 'user_id' => $game['owner_id'], 'recipient_id' => $recipients[array_rand($recipients)], 'bulletin_id' => $bulletinId];
        }

        $oneShots = array_values(array_filter($this->completedGames, fn (array $game): bool => ! $game['is_session_zero'] && $game['campaign_id'] === null && $game['participant_ids'] !== []));
        shuffle($oneShots);

        foreach (array_slice($oneShots, 0, 150) as $game) {
            if (mt_rand() / mt_getrandmax() >= 0.20) {
                continue;
            }

            $bulletinId = (string) Str::uuid7();
            $language = $game['language'];
            $text = self::CAMPAIGN_TEXT['epilogue'][$language];
            $byHost = mt_rand() / mt_getrandmax() < 0.5;
            $author = $byHost ? $game['owner_id'] : $game['participant_ids'][array_rand($game['participant_ids'])];
            // The host's epilogue reaches the table; a player's reaches the host.
            $recipient = $byHost ? $game['participant_ids'][array_rand($game['participant_ids'])] : $game['owner_id'];

            $rows[] = [
                'id' => $bulletinId,
                'game_id' => $game['game_id'],
                'user_id' => $author,
                'content' => $text[array_rand($text)].' '.self::MARKER,
                'expires_at' => now()->addDays(30),
                'is_pinned' => false,
                'created_at' => now()->subDays(random_int(0, 3)),
                'updated_at' => now()->subDays(random_int(0, 3)),
            ];
            $this->bulletinSamples[] = ['game_id' => $game['game_id'], 'user_id' => $author, 'recipient_id' => $recipient, 'bulletin_id' => $bulletinId];
        }

        $this->dryInsertMany('game_bulletins', $rows);
        $this->info('Wrote '.count($rows).' bulletins.');
    }

    /**
     * A player hearing that the campaign's charter is published, and the
     * host hearing that a bulletin was posted on their game.
     *
     * @return list<array{string, BaseNotification}>
     */
    private function campaignAgreementStories(): array
    {
        $stories = [];
        $charters = SessionZeroSurvey::query()->whereIn('id', array_column($this->charterSamples, 'charter_id'))->get()->keyBy('id');
        $campaigns = Campaign::query()->whereIn('id', array_column($this->charterSamples, 'campaign_id'))->get()->keyBy('id');

        foreach ($this->charterSamples as $sample) {
            $charter = $charters->get($sample['charter_id']);
            $campaign = $campaigns->get($sample['campaign_id']);

            if ($charter !== null && $campaign !== null) {
                $stories[] = [$sample['user_id'], new CharterPublished($campaign, $charter)];
            }
        }

        $bulletins = GameBulletin::query()->with('game')->whereIn('id', array_column($this->bulletinSamples, 'bulletin_id'))->get()->keyBy('id');
        $users = $this->storyUsers(array_merge(array_column($this->bulletinSamples, 'user_id'), array_column($this->bulletinSamples, 'recipient_id')));

        foreach ($this->bulletinSamples as $sample) {
            $bulletin = $bulletins->get($sample['bulletin_id']);
            $host = $users->get($sample['user_id']);
            $recipient = $users->get($sample['recipient_id']);

            $bulletinGame = $bulletin?->game;

            if ($bulletinGame !== null && $host !== null && $recipient !== null) {
                $stories[] = [$recipient->id, new BulletinPosted($bulletinGame, $host, $bulletin)];
            }
        }

        return $stories;
    }

    // =========================================================================
    // SESSION ZERO SURVEYS
    // =========================================================================

    /**
     * Write the queued journal recaps (campaign sessions only): the
     * kind=recap, visibility=players entries that feed the journal
     * timeline, Previously On excerpts, and campaign_compleat coverage.
     * insertOrIgnore keeps re-seeds convergent under the one-recap-per-
     * session partial unique index.
     */
    private function createDemoJournalRecaps(): void
    {
        if ($this->recapQueue === []) {
            return;
        }

        $this->newLine();
        $this->info('Writing journal recaps for completed campaign sessions...');

        $batch = [];
        foreach ($this->recapQueue as $recap) {
            $batch[] = [
                'id' => (string) Str::uuid7(),
                'campaign_id' => $recap['campaign_id'],
                'game_id' => $recap['game_id'],
                'author_user_id' => $recap['owner_id'],
                'kind' => 'recap',
                'visibility' => 'players',
                'body' => $recap['body'],
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        $this->dryInsertMany('campaign_journal_entries', $batch);
        $this->info('Wrote '.count($batch).' journal recaps.');
    }

    // =========================================================================
    // SHORT LINKS
    // =========================================================================

    private function createShortLinks(): void
    {
        $this->newLine();
        $this->info('Creating short links for games...');

        $batch = [];
        $total = 0;

        // Create short links for a subset of public and protected games
        // Completed games + scheduled board game sessions + campaign sessions
        $gameIds = [];
        foreach ($this->completedGames as $g) {
            $gameIds[] = ['id' => $g['game_id'], 'owner_id' => $g['owner_id']];
        }
        // Include scheduled board game sessions
        foreach ($this->scheduledBoardGames as $g) {
            $gameIds[] = ['id' => $g['game_id'], 'owner_id' => $g['owner_id']];
        }
        // Include public/protected campaign session games
        foreach ($this->campaignSessionGames as $g) {
            $gameIds[] = ['id' => $g['game_id'], 'owner_id' => $g['owner_id']];
        }
        // Pick ~30% of eligible games to have short links
        shuffle($gameIds);
        $selected = array_slice($gameIds, 0, max(1, (int) (count($gameIds) * 0.30)));

        $usedCodes = [];
        foreach ($selected as $game) {
            // Generate a unique short code (6-8 alphanumeric chars)
            do {
                $code = strtoupper(Str::random(random_int(6, 8)));
            } while (isset($usedCodes[$code]));
            $usedCodes[$code] = true;

            $batch[] = [
                'id' => $this->nextRowId('short_links'),
                'code' => $code,
                'url' => '/games/'.$game['id'],
                'linkable_type' => (new Game)->getMorphClass(),
                'linkable_id' => $game['id'],
                'user_id' => $game['owner_id'],
                'label' => 'Demo share link '.self::MARKER,
                'purpose' => 'share',
                'expires_at' => null,
                'max_hits' => null,
                'hit_count' => random_int(0, 25),
                'last_hit_at' => mt_rand() / mt_getrandmax() < 0.5 ? now()->subDays(random_int(1, 30)) : null,
                'deleted_at' => null,
                'created_at' => now()->subDays(random_int(1, 30)),
                'updated_at' => now(),
            ];

            if (count($batch) >= 500) {
                $this->dryInsertMany('short_links', $batch);
                $total += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->dryInsertMany('short_links', $batch);
            $total += count($batch);
        }

        $this->info("Created {$total} short links for games.");
    }

    // =========================================================================
    // SHORT LINK ATTRIBUTION
    // =========================================================================

    /**
     * Link participants with join_source='short_link' to their game's short link.
     * Short links are created after participants, so we do a post-hoc UPDATE.
     */
    private function assignShortLinkAttribution(): void
    {
        if ($this->dryRun || $this->allUserIds === []) {
            return;
        }

        $this->newLine();
        $this->info('Attributing short link joins...');

        // Process in chunks to avoid oversized IN clauses
        $totalGameUpdated = 0;
        $totalCampaignUpdated = 0;

        // Collect all demo game and campaign IDs for short link matching
        $demoGameIds = DB::table('games')->whereIn('owner_id', $this->allUserIds)->pluck('id');
        $demoCampaignIds = DB::table('campaigns')->whereIn('owner_id', $this->allUserIds)->pluck('id');

        // Game participants
        foreach ($demoGameIds->chunk(500) as $chunk) {
            $updated = DB::update(
                "UPDATE game_participants gp
                    SET short_link_id = sl.id
                    FROM short_links sl
                    WHERE gp.join_source = 'short_link'
                      AND gp.short_link_id IS NULL
                      AND sl.linkable_type = ?
                      AND sl.linkable_id = gp.game_id
                      AND gp.game_id IN (".implode(',', array_fill(0, count($chunk), '?')).')',
                array_merge([Game::class], $chunk->toArray())
            );
            $totalGameUpdated += $updated;
        }

        // Campaign participants
        foreach ($demoCampaignIds->chunk(500) as $chunk) {
            $updated = DB::update(
                "UPDATE campaign_participants cp
                    SET short_link_id = sl.id
                    FROM short_links sl
                    WHERE cp.join_source = 'short_link'
                      AND cp.short_link_id IS NULL
                      AND sl.linkable_type = ?
                      AND sl.linkable_id = cp.campaign_id
                      AND cp.campaign_id IN (".implode(',', array_fill(0, count($chunk), '?')).')',
                array_merge([Campaign::class], $chunk->toArray())
            );
            $totalCampaignUpdated += $updated;
        }

        if ($totalGameUpdated > 0 || $totalCampaignUpdated > 0) {
            $this->info("Attributed {$totalGameUpdated} game + {$totalCampaignUpdated} campaign short link joins.");
        }
    }

    // =========================================================================
    // GM AGGREGATES
    // =========================================================================

    private function updateGmAggregates(): void
    {
        $this->info('Updating GM profile aggregates...');
        $profileIds = array_values($this->gmProfileIds);

        if ($profileIds === []) {
            return;
        }

        // Single aggregate query to get stats for all GM profiles at once
        $stats = DB::table('reviews')
            ->selectRaw('gm_profile_id, COUNT(*) as cnt, ROUND(AVG(rating), 2) as avg')
            ->where('status', 'published')
            ->whereIn('gm_profile_id', $profileIds)
            ->groupBy('gm_profile_id')
            ->get()
            ->keyBy('gm_profile_id');

        // Batched updates using a VALUES CTE joined against gm_profiles.
        // This avoids N individual queries while respecting NOT NULL constraints.
        foreach (array_chunk($profileIds, 100) as $chunk) {

            // Build values list for the CTE with explicit type casts
            $rows = [];
            $bindings = [];
            foreach ($chunk as $profileId) {
                $s = $stats->get($profileId);
                $avgRating = $s !== null ? $s->avg : null;
                $cnt = $s !== null ? (int) $s->cnt : 0;
                $rows[] = '(?::uuid, ?::numeric, ?::integer)';
                $bindings[] = $profileId;
                $bindings[] = $avgRating;
                $bindings[] = $cnt;
            }
            $valuesSql = implode(', ', $rows);

            DB::update(
                "UPDATE gm_profiles p SET
                    average_rating = v.avg_rating,
                    review_count = v.cnt,
                    updated_at = NOW()
                FROM (VALUES {$valuesSql}) AS v(id, avg_rating, cnt)
                WHERE p.id = v.id",
                $bindings
            );
        }

        $this->info('GM aggregates updated ('.count($profileIds).' profiles).');
    }

    // =========================================================================
    // NOTIFICATIONS
    // =========================================================================

    /**
     * Notifications for the demo members, each built by the class that
     * names it. Until 2026-12-06 this block wrote payloads by hand: three of
     * its five classes no longer existed, the payload keys did not match what
     * the classes render, and the rows carried the class name where the
     * application queries by the morph alias — so none of them ever reached
     * a member's bell.
     *
     * A notification is now `new <Class>(demo entities)->toDatabase($member)`:
     * correct by construction, and tied to a real demo game, campaign,
     * review or member.
     */
    private function seedNotifications(): void
    {
        $this->newLine();
        $this->info('Seeding notifications...');

        // The stories are built from the written games, campaigns and events,
        // so a dry run has nothing to count here (the summary says so).
        if ($this->dryRun) {
            return;
        }

        $stories = [
            ...$this->gameStories(),
            ...$this->campaignStories(),
            ...$this->reviewStories(),
            ...$this->followerStories(),
            ...$this->eventStories(),
            ...$this->campaignAgreementStories(),
        ];

        // About 15% of the members get one to four notifications each. The
        // stories are taken evenly across their kinds, so that a small demo
        // still tells every story the platform has.
        shuffle($stories);
        $stories = $this->takeEvenlyAcrossKinds($stories, max(1, (int) (count($this->allUserIds) * 0.15 * 2.5)));

        $users = $this->storyUsers(array_unique(array_column($stories, 0)));

        $rows = [];
        $seeded = 0;
        $notified = [];

        foreach ($stories as [$notifiableId, $notification]) {
            $notifiable = $users->get($notifiableId);

            if ($notifiable === null) {
                continue;
            }

            $at = now()->subDays(random_int(0, 13))->subMinutes(random_int(0, 1439));
            $notified[$notifiableId] = true;
            $rows[] = [
                'id' => (string) Str::uuid(),
                'type' => $notification::class,
                'notifiable_type' => (new User)->getMorphClass(),
                'notifiable_id' => $notifiableId,
                'data' => json_encode($notification->toDatabase($notifiable)),
                'read_at' => mt_rand() / mt_getrandmax() < 0.60 ? $at->copy()->addHours(random_int(1, 48)) : null,
                'created_at' => $at,
                'updated_at' => $at,
            ];
            $seeded++;

            if (count($rows) >= 500) {
                $this->dryInsertMany('notifications', $rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            $this->dryInsertMany('notifications', $rows);
        }

        $this->info("Seeded {$seeded} notifications for ".count($notified).' users.');
    }

    /**
     * Stories about a single game: being invited, approved, reminded and
     * moved off a waitlist for a player; an application, a join and a
     * cancellation for the host; the debriefing of a game that is over.
     *
     * @return list<array{string, BaseNotification}>
     */
    private function gameStories(): array
    {
        $organizers = array_column($this->gmInfo, 'id');
        $sample = fn (string $status, int $limit): \Illuminate\Database\Eloquent\Collection => Game::query()
            ->whereIn('owner_id', $organizers)
            ->where('status', $status)
            ->whereNull('campaign_id')
            ->inRandomOrder()
            ->limit($limit)
            ->get();

        $scheduled = $sample(GameStatus::Scheduled->value, 240);
        $cancelled = $sample(GameStatus::Canceled->value, 40);
        $completed = $sample(GameStatus::Completed->value, 120);
        $games = $scheduled->concat($cancelled)->concat($completed);

        $players = $this->playersByGame(self::stringIds($games->modelKeys()));
        $users = $this->storyUsers(self::stringIds([
            ...$games->pluck('owner_id')->all(),
            ...array_merge(...($players === [] ? [[]] : array_values($players))),
        ]));

        $stories = [];
        $roster = function (Game $game) use ($players, $users): array {
            $host = $users->get($game->owner_id);
            $playerIds = $players[$game->id] ?? [];

            if ($host === null || $playerIds === []) {
                return [null, null];
            }

            return [$host, $users->get($playerIds[array_rand($playerIds)])];
        };

        foreach ($scheduled as $game) {
            [$host, $player] = $roster($game);

            if ($host === null || $player === null) {
                continue;
            }

            $stories[] = [$player->id, new EntityInvitation($game, $host)];
            $stories[] = [$player->id, new ApplicationApproved($game, 'game', $host)];
            $stories[] = [$player->id, new SessionReminder($game, '24h')];
            $stories[] = [$player->id, new WaitlistPromoted($game, $game->date_time?->copy()->subHours(20))];
            $stories[] = [$host->id, new NewApplication($player, $game, 'game')];
            $stories[] = [$host->id, new ParticipantJoined($player, $game, 'game')];
        }

        foreach ($cancelled as $game) {
            [, $player] = $roster($game);

            if ($player !== null) {
                $stories[] = [$player->id, new EntityCancelled($game)];
            }
        }

        foreach ($completed as $game) {
            [, $player] = $roster($game);

            if ($player !== null) {
                $stories[] = [$player->id, new DebriefingAvailable($game)];
            }
        }

        return $stories;
    }

    /**
     * Stories about a campaign: a new session, a recap and a move off the
     * bench for a player; an application and a join for the host.
     *
     * @return list<array{string, BaseNotification}>
     */
    private function campaignStories(): array
    {
        $organizers = array_column($this->gmInfo, 'id');

        $sessions = Game::query()
            ->whereIn('owner_id', $organizers)
            ->whereNotNull('campaign_id')
            ->whereIn('status', [GameStatus::Scheduled->value, GameStatus::Completed->value])
            ->inRandomOrder()
            ->limit(160)
            ->get();

        if ($sessions->isEmpty()) {
            return [];
        }

        $campaigns = Campaign::query()->whereIn('id', $sessions->pluck('campaign_id')->unique()->all())->get()->keyBy('id');

        $players = DB::table('campaign_participants')
            ->whereIn('campaign_id', $campaigns->modelKeys())
            ->where('status', ParticipantStatus::Approved->value)
            ->where('role', ParticipantRole::Player->value)
            ->get()
            ->groupBy('campaign_id')
            ->map(fn (Collection $rows): array => self::stringIds($rows->pluck('user_id')->all()))
            ->all();

        $users = $this->storyUsers(self::stringIds([
            ...$sessions->pluck('owner_id')->all(),
            ...array_merge(...($players === [] ? [[]] : array_values($players))),
        ]));

        $stories = [];

        foreach ($sessions as $session) {
            $campaignId = $session->campaign_id;
            $campaign = $campaignId !== null ? $campaigns->get($campaignId) : null;
            $host = $users->get($session->owner_id);
            $playerIds = $campaignId !== null ? ($players[$campaignId] ?? []) : [];

            if ($campaign === null || $host === null || $playerIds === []) {
                continue;
            }

            $player = $users->get($playerIds[array_rand($playerIds)]);

            if ($player === null) {
                continue;
            }

            if ($session->status === GameStatus::Completed) {
                $stories[] = [$player->id, new RecapPosted($session, $host)];
                $stories[] = [$player->id, new PromotedFromBench($session)];
                $stories[] = [$player->id, new PlayerBenched($session, 'campaign')];
            }

            $stories[] = [$player->id, new SessionAddedToCampaign($session, $campaign)];
            $stories[] = [$player->id, new EntityInvitation($campaign, $host)];
            $stories[] = [$host->id, new NewApplication($player, $campaign, 'campaign')];
            $stories[] = [$host->id, new ParticipantJoined($player, $campaign, 'campaign')];
        }

        return $stories;
    }

    /**
     * A host hearing that a player reported a review, for the reviews the
     * demo wrote.
     *
     * @return list<array{string, BaseNotification}>
     */
    private function reviewStories(): array
    {
        $reviews = Review::query()
            ->with('reviewable')
            ->whereIn('reviewer_id', $this->playerIds)
            ->inRandomOrder()
            ->limit(120)
            ->get();

        $stories = [];
        $reviewerIds = $reviews->pluck('reviewer_id')->unique()->all();
        $users = $this->storyUsers(self::stringIds($reviewerIds));

        foreach ($reviews as $review) {
            $reviewer = $users->get($review->reviewer_id);

            /** @var Game|Campaign|null $reviewable */
            $reviewable = $review->reviewable;

            if ($reviewer === null || $reviewable === null) {
                continue;
            }

            $host = $this->storyUsers(self::stringIds([$reviewable->owner_id]))->get($reviewable->owner_id);

            if ($host !== null) {
                $stories[] = [$host->id, new ReviewReported($review, $reviewer)];
            }
        }

        return $stories;
    }

    /**
     * A game master hearing that someone new follows them.
     *
     * @return list<array{string, BaseNotification}>
     */
    private function followerStories(): array
    {
        $followers = [];
        $gmIds = [];

        foreach ($this->gmFollowers as $gmId => $followerIds) {
            if ($followerIds !== []) {
                $gmIds[] = $gmId;
                $followers[] = $followerIds[array_rand($followerIds)];
            }
        }

        $users = $this->storyUsers([...$gmIds, ...$followers]);
        $stories = [];

        foreach ($gmIds as $index => $gmId) {
            $follower = $users->get($followers[$index]);
            $gameMaster = $users->get($gmId);

            if ($follower !== null && $gameMaster !== null) {
                $stories[] = [$gameMaster->id, new NewFollower($follower)];
            }
        }

        return $stories;
    }

    /**
     * The first stories up to the budget, going round through the kinds so
     * no kind is left out while another is told twice.
     *
     * @param  list<array{string, BaseNotification}>  $stories
     * @return list<array{string, BaseNotification}>
     */
    private function takeEvenlyAcrossKinds(array $stories, int $budget): array
    {
        $byKind = [];

        foreach ($stories as $story) {
            $byKind[$story[1]::class][] = $story;
        }

        $picked = [];

        while ($budget > 0 && $byKind !== []) {
            foreach ($byKind as $kind => $ofKind) {
                if ($budget === 0) {
                    break;
                }

                $picked[] = array_pop($ofKind);
                $budget--;

                if ($ofKind === []) {
                    unset($byKind[$kind]);
                } else {
                    $byKind[$kind] = $ofKind;
                }
            }
        }

        return $picked;
    }

    /**
     * @param  array<int, string>  $userIds
     * @return \Illuminate\Database\Eloquent\Collection<string, User>
     */
    private function storyUsers(array $userIds): \Illuminate\Database\Eloquent\Collection
    {
        return User::query()->whereIn('id', array_values(array_unique($userIds)))->get()->keyBy('id');
    }

    /**
     * The approved players of each game, by game id.
     *
     * @param  list<string>  $gameIds
     * @return array<int|string, list<string>>
     */
    private function playersByGame(array $gameIds): array
    {
        if ($gameIds === []) {
            return [];
        }

        return DB::table('game_participants')
            ->whereIn('game_id', $gameIds)
            ->where('status', ParticipantStatus::Approved->value)
            ->where('role', ParticipantRole::Player->value)
            ->get()
            ->groupBy('game_id')
            ->map(fn (Collection $rows): array => self::stringIds($rows->pluck('user_id')->all()))
            ->all();
    }

    // =========================================================================
    // ATTENDANCE REPORTS
    // =========================================================================

    private function createAttendanceReports(): void
    {
        if ($this->attendanceReportQueue === []) {
            return;
        }

        $this->newLine();
        $this->info('Creating attendance reports...');
        $batch = [];
        $total = 0;

        $bar = $this->output->createProgressBar(count($this->attendanceReportQueue));
        $bar->setRedrawFrequency(200);
        $bar->start();

        foreach ($this->attendanceReportQueue as $entry) {
            $attendanceStatus = $entry['attendance'];
            $weight = $attendanceStatus === AttendanceStatus::Attended->value ? 1.0 : -0.5;

            $batch[] = [
                'id' => (string) Str::uuid7(),
                'game_id' => $entry['game_id'],
                'reporter_id' => $entry['owner_id'],
                'reported_id' => $entry['reported_id'],
                'status' => $attendanceStatus,
                'weight_applied' => $weight,
                'is_corroborated' => $attendanceStatus === AttendanceStatus::Attended->value
                    ? mt_rand() / mt_getrandmax() < 0.30
                    : false,
                'quarantined' => false,
                'created_at' => now()->subDays(random_int(1, 30)),
                'updated_at' => now(),
            ];
            $total++;

            if (count($batch) >= 500) {
                $this->dryInsertMany('attendance_reports', $batch);
                $batch = [];
            }
            $bar->advance();
        }

        if ($batch !== []) {
            $this->dryInsertMany('attendance_reports', $batch);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Created {$total} attendance reports.");
    }

    // =========================================================================
    // SESSION DEBRIEFINGS
    // =========================================================================

    private function createSessionDebriefings(): void
    {
        if ($this->completedGames === []) {
            return;
        }

        $this->newLine();
        $this->info('Creating session debriefings...');
        $batch = [];
        $total = 0;
        $toolTypes = ['debriefing', 'stars-and-wishes'];

        $bar = $this->output->createProgressBar(count($this->completedGames));
        $bar->setRedrawFrequency(200);
        $bar->start();

        foreach ($this->completedGames as $game) {
            // ~30% of completed sessions get debriefings from 1-3 participants
            if (mt_rand() / mt_getrandmax() > 0.30) {
                $bar->advance();

                continue;
            }

            $participants = array_values(array_filter(
                $game['participant_ids'],
                fn ($pid) => $pid !== $game['owner_id']
            ));

            if ($participants === []) {
                $bar->advance();

                continue;
            }

            $debriefCount = random_int(1, min(3, count($participants)));
            $debriefKeys = $this->randomKeys($participants, $debriefCount);

            foreach ($debriefKeys as $k) {
                $toolType = $toolTypes[array_rand($toolTypes)];

                $language = $game['language'];
                $responses = $toolType === 'debriefing'
                    ? [
                        'what_worked' => $language === 'de'
                            ? 'Gute Dynamik in der Gruppe.'
                            : 'Good group dynamics this game.',
                        'what_improved' => $language === 'de'
                            ? 'Tempo könnte etwas schneller sein.'
                            : 'Pacing could be a bit tighter.',
                    ]
                    : [
                        'stars' => $language === 'de'
                            ? 'Weltbau war faszinierend.'
                            : 'Worldbuilding was captivating.',
                        'wishes' => $language === 'de'
                            ? 'Mehr Exploration in der nächsten Runde.'
                            : 'More exploration next game.',
                    ];

                $batch[] = [
                    'id' => (string) Str::uuid7(),
                    'game_id' => $game['game_id'],
                    'user_id' => $participants[(int) $k],
                    'tool_type' => $toolType,
                    'responses' => json_encode($responses),
                    'submitted_at' => now()->subDays(random_int(1, 14)),
                    'created_at' => now()->subDays(random_int(3, 21)),
                    'updated_at' => now(),
                ];
                $total++;

                if (count($batch) >= 500) {
                    $this->dryInsertMany('session_debriefings', $batch);
                    $batch = [];
                }
            }

            $bar->advance();
        }

        if ($batch !== []) {
            $this->dryInsertMany('session_debriefings', $batch);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Created {$total} session debriefings.");
    }

    // =========================================================================
    // ACTIVITY LOGS
    // =========================================================================

    private function seedActivityLogs(): void
    {
        $this->newLine();
        $this->info('Seeding activity logs...');

        $batch = [];
        $total = 0;

        // Activity events to generate, each with a builder function
        $eventBuilders = [
            // game_created: GM creates a game
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => Game::class,
                'subject_id' => null,
                'event_type' => ActivityType::GameCreated->value,
                'properties' => json_encode(['game_name' => 'Demo game '.self::MARKER]),
                'created_at' => now()->subDays(random_int(3, 60)),
            ],
            // player_joined: player joins a game
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => Game::class,
                'subject_id' => null,
                'event_type' => ActivityType::PlayerJoined->value,
                'properties' => json_encode(['game_name' => 'Demo game '.self::MARKER]),
                'created_at' => now()->subDays(random_int(1, 30)),
            ],
            // follow_received: user gained a follower
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => User::class,
                'subject_id' => null,
                'event_type' => ActivityType::FollowReceived->value,
                'properties' => json_encode(['follower_name' => 'Demo user '.self::MARKER]),
                'created_at' => now()->subDays(random_int(1, 45)),
            ],
            // review_received: GM received a review
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => Game::class,
                'subject_id' => null,
                'event_type' => ActivityType::ReviewReceived->value,
                'properties' => json_encode(['rating' => random_int(2, 5)]),
                'created_at' => now()->subDays(random_int(1, 30)),
            ],
            // game_completed: GM completed a game
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => Game::class,
                'subject_id' => null,
                'event_type' => ActivityType::GameCompleted->value,
                'properties' => json_encode(['game_name' => 'Demo game '.self::MARKER]),
                'created_at' => now()->subDays(random_int(1, 30)),
            ],
            // campaign_created: GM started a campaign
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => Campaign::class,
                'subject_id' => null,
                'event_type' => ActivityType::CampaignCreated->value,
                'properties' => json_encode(['campaign_name' => 'Demo campaign '.self::MARKER]),
                'created_at' => now()->subDays(random_int(7, 60)),
            ],
            // session_scheduled: upcoming session reminder
            fn (string $uid) => [
                'user_id' => $uid,
                'subject_type' => Game::class,
                'subject_id' => null,
                'event_type' => ActivityType::SessionScheduled->value,
                'properties' => json_encode(['game_name' => 'Demo game '.self::MARKER]),
                'created_at' => now()->subDays(random_int(0, 14)),
            ],
        ];

        // ~40% of users get 2-8 activity log entries
        $activeCount = max(1, (int) (count($this->allUserIds) * 0.40));
        $shuffled = $this->allUserIds;
        shuffle($shuffled);
        $activeUsers = array_slice($shuffled, 0, $activeCount);

        $bar = $this->output->createProgressBar(count($activeUsers));
        $bar->setRedrawFrequency(200);
        $bar->start();

        foreach ($activeUsers as $uid) {
            $count = random_int(2, 8);
            for ($i = 0; $i < $count; $i++) {
                $builder = $eventBuilders[array_rand($eventBuilders)];
                $row = $builder($uid);
                $row['id'] = (string) Str::uuid7();
                $batch[] = $row;
                $total++;

                if (count($batch) >= 500) {
                    $this->dryInsertMany('activity_logs', $batch);
                    $batch = [];
                }
            }
            $bar->advance();
        }

        if ($batch !== []) {
            $this->dryInsertMany('activity_logs', $batch);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Seeded {$total} activity log entries for {$activeCount} users.");
    }

    // =========================================================================
    // LINKED ACCOUNTS
    // =========================================================================

    private function createLinkedAccounts(): void
    {
        $this->newLine();
        $this->info('Creating linked accounts...');

        // ~30% of GMs get a BGG linked account
        $gmCount = max(1, (int) (count($this->gmInfo) * 0.30));
        $shuffled = $this->gmInfo;
        shuffle($shuffled);
        $linkedGms = array_slice($shuffled, 0, $gmCount);

        $batch = [];
        foreach ($linkedGms as $gm) {
            $bggUsername = strtolower(Str::random(random_int(5, 15)));

            $batch[] = [
                'id' => (string) Str::uuid7(),
                'user_id' => $gm['id'],
                'provider' => 'bgg',
                'provider_user_id' => $bggUsername,
                'token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'provider_meta' => json_encode(['username' => $bggUsername]),
                'created_at' => now()->subDays(random_int(14, 90)),
                'updated_at' => now(),
            ];

            if (count($batch) >= 500) {
                $this->dryInsertMany('linked_accounts', $batch);
                $batch = [];
            }
        }

        // ~5% of all users get a Google linked account
        $googleCount = max(1, (int) (count($this->allUserIds) * 0.05));
        $shuffledUsers = $this->allUserIds;
        shuffle($shuffledUsers);
        $googleUsers = array_slice($shuffledUsers, 0, $googleCount);

        foreach ($googleUsers as $uid) {
            $batch[] = [
                'id' => (string) Str::uuid7(),
                'user_id' => $uid,
                'provider' => OAuthProvider::Google->value,
                'provider_user_id' => (string) random_int(100000000000, 999999999999),
                'token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'provider_meta' => null,
                'created_at' => now()->subDays(random_int(7, 60)),
                'updated_at' => now(),
            ];

            if (count($batch) >= 500) {
                $this->dryInsertMany('linked_accounts', $batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->dryInsertMany('linked_accounts', $batch);
        }

        $this->info("Created linked accounts: {$gmCount} BGG + {$googleCount} Google.");
    }

    // =========================================================================
    // MEMBERSHIPS
    // =========================================================================

    /**
     * Give every demo game master a membership, as in the application: the
     * Game Master role exists only while a membership does (GmRoleService::
     * isGmActive), so there is no game master without one.
     *
     * Three kinds, as in production:
     *  - paid members (--subscribers): a Paddle subscription — the customer,
     *    the subscription, its item and one transaction per billing date —
     *    which is what /membership and the billing portal read for a paid
     *    member;
     *  - comp grants: a local subscription with source "comp" and a reason;
     *  - everyone else: the free local Game Master plan as a self-serve
     *    subscription, which is what /membership gives a new game master for
     *    as long as that plan is open. Once it is closed to self-serve
     *    (metadata.legacy_free), only a payment or a comp makes a game
     *    master, so everyone who is not comped is then a paid member.
     *
     * Until 2026-12-06 this block filed the first plan flagged gm_plan — "GM
     * Monthly", a Paddle plan — as a local subscription: a row no real flow
     * can write, and one that left the paid surfaces empty.
     *
     * @param  array<int, string>  $gmUserIds
     */
    private function createGmMemberships(array $gmUserIds): void
    {
        $this->newLine();
        $this->info('Giving the game masters their memberships...');

        // The same two lookups the application makes: the local plan through
        // GmRoleService::activateGmSubscription(), a paid one through checkout.
        $freePlan = MembershipType::active()
            ->where('type', 'local')
            ->whereJsonContains('metadata->gm_plan', true)
            ->orderBy('price_cents')
            ->first();

        $paidPlans = MembershipType::active()
            ->where('type', 'paddle')
            ->whereJsonContains('metadata->gm_plan', true)
            ->orderBy('duration_months')
            ->get();

        $monthly = $paidPlans->firstWhere('duration_months', 1);
        $annual = $paidPlans->firstWhere('duration_months', '>=', 12);

        $total = count($gmUserIds);
        $shuffled = $gmUserIds;
        shuffle($shuffled);

        $compCount = intdiv($total, self::COMPS_ONE_IN);
        $freeIsOpen = $freePlan !== null && ($freePlan->metadata['legacy_free'] ?? false) !== true;

        if ($monthly === null && ! $freeIsOpen) {
            $this->warn('No GM membership plan found — run MembershipTypeSeeder first. The demo game masters hold no membership.');

            return;
        }

        // While the free plan is open, --subscribers says how many pay; once
        // it is closed, only a payment or a comp makes a game master.
        $paidCount = $monthly === null ? 0 : ($freeIsOpen ? min($this->totalSubscribers, $total) : $total);
        $paidCount = max(0, min($paidCount, $total - $compCount));
        $compIds = array_slice($shuffled, $paidCount, $compCount);
        $freeIds = $freeIsOpen ? array_slice($shuffled, $paidCount + $compCount) : [];

        if ($monthly !== null) {
            $this->createPaidMemberships(array_slice($shuffled, 0, $paidCount), $monthly, $annual);
        }
        $this->createLocalGmSubscriptions($compIds, $freePlan, LocalSubscriptionSource::Comp);
        $this->createLocalGmSubscriptions($freeIds, $freePlan, LocalSubscriptionSource::SelfServe);

        $counts = $this->membershipCounts;
        $this->info("Memberships: {$counts['paid']} paid, {$counts['comp']} comp, {$counts['free']} on the free plan.");
    }

    /**
     * A paid member, as Paddle leaves the record: the customer, the "default"
     * subscription with its item, and one completed transaction per billing
     * date since. The amounts are the plan's advertised price with VAT
     * included. The item carries the configured price id, or a demo one when
     * no Paddle price is configured.
     *
     * The four tables take their ids from sequences and have no foreign key;
     * the ids are left to the database, and the teardown removes the rows by
     * member.
     *
     * @param  array<int, string>  $userIds
     */
    private function createPaidMemberships(array $userIds, MembershipType $monthly, ?MembershipType $annual): void
    {
        if ($userIds === []) {
            return;
        }

        $now = now();
        $billableType = (new User)->getMorphClass();
        $customers = [];
        $subscriptions = [];

        /** @var array<string, array{user: string, price: string, total: string, tax: string, dates: list<Carbon>, next: Carbon, cancelling: bool}> $billing */
        $billing = [];

        foreach ($userIds as $userId) {
            $onAnnual = $annual !== null && random_int(1, 100) <= self::PAID_ANNUAL_PERCENT;
            $plan = $onAnnual ? $annual : $monthly;
            $startedAt = $now->copy()->subDays(random_int(60, 150))->setTimezone('UTC');
            $paddleId = 'sub_demo_'.bin2hex(random_bytes(8));

            // One billing date per period since the start; the first date
            // after now is the next one.
            $dates = [];
            $date = $startedAt->copy();

            while ($date->lessThanOrEqualTo($now)) {
                $dates[] = $date->copy();
                $date = $onAnnual ? $date->copy()->addYear() : $date->copy()->addMonthNoOverflow();
            }

            $priceCents = $plan->price_cents;
            $taxCents = $priceCents - (int) round($priceCents / self::VAT_RATE);
            $configuredPrice = $plan->paddle_price_id;

            $customers[] = [
                'billable_type' => $billableType,
                'billable_id' => $userId,
                'paddle_id' => 'ctc_demo_'.bin2hex(random_bytes(8)),
                'name' => $this->userNameMap[$userId] ?? 'Demo Game Master',
                'email' => $this->userEmailMap[$userId] ?? null,
                'trial_ends_at' => null,
                'created_at' => $startedAt->copy()->subDays(3),
                'updated_at' => $startedAt->copy()->subDays(3),
            ];

            // A member who cancelled keeps the plan until the next billing
            // date: the subscription stays active and carries that date.
            $cancelling = random_int(1, 100) <= self::PAID_CANCEL_AT_PERIOD_END_PERCENT;

            $subscriptions[] = [
                'billable_type' => $billableType,
                'billable_id' => $userId,
                'type' => CashierSubscription::DEFAULT_TYPE,
                'paddle_id' => $paddleId,
                'status' => CashierSubscription::STATUS_ACTIVE,
                'trial_ends_at' => null,
                'paused_at' => null,
                'ends_at' => $cancelling ? $date->copy() : null,
                'created_at' => $startedAt,
                'updated_at' => $startedAt,
            ];

            $billing[$paddleId] = [
                'user' => $userId,
                'price' => filled($configuredPrice) ? $configuredPrice : ($onAnnual ? 'pri_demo_gm_annual' : 'pri_demo_gm_monthly'),
                'total' => number_format($priceCents / 100, 2, '.', ''),
                'tax' => number_format($taxCents / 100, 2, '.', ''),
                'dates' => $dates,
                'next' => $date->copy(),
                'cancelling' => $cancelling,
            ];
        }

        foreach (array_chunk($customers, 500) as $chunk) {
            $this->dryInsertMany('customers', $chunk);
        }

        foreach (array_chunk($subscriptions, 500) as $chunk) {
            $this->dryInsertMany('subscriptions', $chunk);
        }

        $this->membershipCounts['paid'] += count($userIds);

        if ($this->dryRun) {
            foreach ($billing as $entry) {
                $this->dryInsertMany('subscription_items', [['subscription_id' => 0]]);

                foreach ($entry['dates'] as $billedAt) {
                    $this->dryInsertMany('transactions', [['billed_at' => $billedAt]]);
                }
            }

            return;
        }

        /** @var array<string, int> $subscriptionIds paddle id => subscriptions.id */
        $subscriptionIds = DB::table('subscriptions')
            ->whereIn('paddle_id', array_keys($billing))
            ->pluck('id', 'paddle_id')
            ->all();

        $items = [];
        $transactions = [];
        $invoice = 7000001;

        foreach ($billing as $paddleId => $entry) {
            $firstDate = $entry['dates'][0];

            $items[] = [
                'subscription_id' => $subscriptionIds[$paddleId],
                'product_id' => 'pro_demo_gm',
                'price_id' => $entry['price'],
                'status' => CashierSubscription::STATUS_ACTIVE,
                'quantity' => 1,
                'created_at' => $firstDate,
                'updated_at' => $now,
            ];

            foreach ($entry['dates'] as $billedAt) {
                $transactions[] = [
                    'billable_type' => $billableType,
                    'billable_id' => $entry['user'],
                    'paddle_id' => 'txn_demo_'.bin2hex(random_bytes(8)),
                    'paddle_subscription_id' => $paddleId,
                    // Paddle's invoice-number shape: two-digit year and a counter.
                    'invoice_number' => sprintf('%s-%07d', $billedAt->format('y'), $invoice++),
                    'status' => CashierTransaction::STATUS_COMPLETED,
                    'total' => $entry['total'],
                    'tax' => $entry['tax'],
                    'currency' => 'EUR',
                    'billed_at' => $billedAt,
                    'created_at' => $billedAt,
                    'updated_at' => $billedAt,
                ];
            }
        }

        foreach (array_chunk($items, 500) as $chunk) {
            $this->dryInsertMany('subscription_items', $chunk);
        }

        foreach (array_chunk($transactions, 500) as $chunk) {
            $this->dryInsertMany('transactions', $chunk);
        }
    }

    /**
     * A local subscription on the free Game Master plan — a comp grant (with
     * the admin's reason; some dated) or the member's own activation. The
     * demo has no admin, so a comp's granted_by stays empty rather than name
     * someone who did not grant it.
     *
     * @param  array<int, string>  $userIds
     */
    private function createLocalGmSubscriptions(array $userIds, ?MembershipType $plan, LocalSubscriptionSource $source): void
    {
        if ($userIds === [] || $plan === null) {
            return;
        }

        $isComp = $source === LocalSubscriptionSource::Comp;
        $rows = [];

        foreach ($userIds as $userId) {
            $startsAt = now()->subDays(random_int(60, 150));
            // A dated comp runs from its start for a good while; it never
            // starts in the past far enough to have run out.
            $endsAt = $isComp && random_int(1, 100) <= 25 ? $startsAt->copy()->addDays(random_int(200, 400)) : null;

            $rows[] = [
                'id' => (string) Str::uuid7(),
                'user_id' => $userId,
                'membership_type_id' => $plan->id,
                'status' => 'active',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'canceled_at' => null,
                'source' => $source->value,
                'granted_by' => null,
                'reason' => $isComp ? self::COMP_REASONS[array_rand(self::COMP_REASONS)] : null,
                'created_at' => $startsAt->copy(),
                'updated_at' => $startsAt->copy(),
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->dryInsertMany('local_subscriptions', $chunk);
        }

        $this->membershipCounts[$isComp ? 'comp' : 'free'] += count($userIds);
    }

    // =========================================================================
    // TEAMS
    // =========================================================================

    /**
     * The league-style play groups (TEAMS): one per hub, each with a captain
     * from the hub's demo game masters and up to eight of its players.
     *
     * Rows are inserted directly — no model event, no notification — like the
     * rest of this seeder.
     */
    private function createTeams(): void
    {
        $this->newLine();
        $this->info('Creating the demo teams...');
        $now = now();
        $teamRows = [];
        $memberRows = [];
        $membersByCity = [];

        foreach ($this->playerIds as $playerId) {
            $membersByCity[$this->cityForUser($playerId)][] = $playerId;
        }

        foreach (self::TEAMS as $team) {
            $captains = array_values(array_filter($this->gmInfo, fn (array $gm): bool => $gm['city'] === $team['city']));

            if ($captains === []) {
                $captains = $this->gmInfo;
            }
            $players = $membersByCity[$team['city']] ?? $this->playerIds;

            if ($captains === [] || $players === []) {
                $this->warn("No captain or no players for the team {$team['name']} — skipped.");

                continue;
            }

            $captainId = $captains[array_rand($captains)]['id'];
            $others = array_values(array_diff($players, [$captainId]));
            shuffle($others);
            $memberIds = array_merge([$captainId], array_slice($others, 0, 8));
            $teamId = (string) Str::uuid7();
            $foundedAt = Carbon::parse($team['founded'].'-03-01', 'UTC');

            $teamRows[] = [
                'id' => $teamId,
                'name' => $team['name'].' '.self::MARKER,
                'slug' => Str::slug($team['name']).'-'.Str::random(6),
                'description' => json_encode($team['description']),
                'city' => $team['city'],
                'country' => 'DEU',
                'logo_url' => null,
                'primary_color' => $team['colours'][0],
                'secondary_color' => $team['colours'][1],
                'founded_year' => $team['founded'],
                'website' => null,
                'social_links' => json_encode([]),
                'is_active' => true,
                'created_at' => $foundedAt,
                'updated_at' => $foundedAt,
                'created_by' => $captainId,
                'language' => $team['language'],
                'seo_title' => null,
                'seo_description' => null,
            ];

            foreach ($memberIds as $memberId) {
                $isCaptain = $memberId === $captainId;
                $joinedAt = $isCaptain ? $foundedAt : $now->copy()->subDays(random_int(1, 700));

                $memberRows[] = [
                    'id' => (string) Str::uuid7(),
                    'team_id' => $teamId,
                    'user_id' => $memberId,
                    'role' => $isCaptain ? 'captain' : 'player',
                    'status' => 'active',
                    'jersey_number' => null,
                    'position' => null,
                    'joined_at' => $joinedAt,
                    'left_at' => null,
                    'invited_by' => $isCaptain ? null : $captainId,
                    'notes' => null,
                ];
            }
        }

        $this->dryInsertMany('teams', $teamRows);
        $this->dryInsertMany('team_members', $memberRows);
        $this->info('Created '.count($teamRows).' teams with '.count($memberRows).' members.');
    }

    // =========================================================================
    // SUMMARY
    // =========================================================================

    /**
     * Fresh hub pages after the seed. The registry caches each hub's
     * resolution, and a hub's snapshot columns (members, upcoming activity,
     * verified venues) are written by the hourly recompute — on a fresh demo
     * database both would otherwise be empty until the next hour.
     */
    private function refreshHubs(): void
    {
        if ($this->dryRun) {
            return;
        }

        app(CityDirectoryService::class)->forgetAll();

        if (Artisan::call('cityhubs:recompute') !== self::SUCCESS) {
            $this->warn('Hub snapshots were not refreshed — run "php artisan cityhubs:recompute".');
        }
    }

    /**
     * Put a table's id sequence past the ids this seeder wrote by hand.
     *
     * An explicit id does not advance the sequence. On a fresh database the
     * demo's short links take ids 1..n while the sequence stays where it was,
     * and the next real short link — a member's share link on the same
     * database — asks for an id the demo already holds.
     *
     * Only the billing tables are left alone: their ids come from the
     * database in the first place.
     */
    private function advanceIdSequence(string $table): void
    {
        if ($this->dryRun) {
            return;
        }

        $sequence = (object) DB::selectOne('select pg_get_serial_sequence(?, ?) as name', [$table, 'id']);
        DB::select('select setval(?, coalesce((select max(id) from '.$table.'), 1))', [$sequence->name]);
    }

    /** Rows of a table keyed directly by a demo member. */
    private function countOwned(string $table, string $column): int
    {
        return DB::table($table)->whereIn($column, $this->allUserIds)->count();
    }

    /** Rows of a table that hang off the demo members' campaigns. */
    private function countOwnedThrough(string $table, string $column, string $ownerColumn): int
    {
        return DB::table($table)
            ->whereIn($column, fn ($query) => $query->select('id')->from('campaigns')->whereIn($ownerColumn, $this->allUserIds))
            ->count();
    }

    /** Rows stored for demo members: a notification carries the member's morph alias beside the id. */
    private function countNotifications(): int
    {
        return DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $this->allUserIds)
            ->count();
    }

    /** The three kinds of membership the demo game masters hold, for the summary table. */
    private function membershipSplit(): string
    {
        $counts = $this->membershipCounts;

        return number_format($counts['paid']).' / '.number_format($counts['comp']).' / '.number_format($counts['free']);
    }

    private function printSummary(): void
    {
        $this->newLine();
        $header = $this->dryRun ? 'DRY RUN — SIMULATED SEED SUMMARY' : 'DEMO DATA SEED COMPLETE';
        $this->info('╔══════════════════════════════════════════════════╗');
        $this->info('║'.str_pad($header, 48, ' ', STR_PAD_BOTH).'║');
        $this->info('╚══════════════════════════════════════════════════╝');
        $this->newLine();

        $marker = self::MARKER;
        $totalLocations = array_sum(array_map('count', $this->locationsByCity));

        if ($this->dryRun) {
            // In dry-run, use tracked counts instead of querying the DB
            $rows = [];
            foreach ($this->dryCounts as $table => $count) {
                $rows[] = [$table, number_format($count)];
            }
            $rows[] = ['', ''];
            $rows[] = ['Total users (simulated)', number_format(count($this->allUserIds))];
            $rows[] = ['GMs (simulated)', number_format(count($this->gmInfo))];
            $rows[] = ['GM memberships: paid / comp / free (simulated)', self::membershipSplit()];
            $rows[] = ['Locations (simulated)', number_format($totalLocations)];
            $rows[] = ['Completed board games (simulated)', number_format(count($this->completedGames))];
            $rows[] = ['Journal recaps queued', number_format(count($this->recapQueue))];
            $rows[] = ['Charters, goals, character changes, bulletins, journal', 'not simulated — composed from the written campaigns in a real run'];
            $rows[] = ['Notifications', 'not simulated — built from the written games, campaigns and events in a real run'];

            $this->table(['Table / Metric', 'Rows'], $rows);
            $this->newLine();
            $this->warn('⚠ No data was written to the database.');
            $this->info('Run without --dry-run to apply for real.');
        } else {
            // Use in-memory counts where possible; fall back to owner_id queries
            // (name is jsonb so LIKE requires a text cast and won't use indexes)
            $gCount = Game::whereIn('owner_id', $this->allUserIds)->count();
            $cCount = DB::table('campaigns')->whereIn('owner_id', $this->allUserIds)->count();
            $rCount = DB::table('reviews')
                ->where('reviewable_type', (new Game)->getMorphClass())
                ->whereIn('reviewable_id', fn ($q) => $q->select('id')->from('games')->whereIn('owner_id', $this->allUserIds))
                ->count();
            $fCount = DB::table('user_relationships')
                ->whereIn('user_id', $this->allUserIds)
                ->count();
            $pCount = DB::table('game_participants')
                ->whereIn('game_id', fn ($q) => $q->select('id')->from('games')->whereIn('owner_id', $this->allUserIds))
                ->count();

            $this->table(['Metric', 'Count'], [
                ['Total users', number_format(count($this->allUserIds))],
                ['Game organizers (GMs)', number_format(count($this->gmInfo))],
                ['GM memberships: paid / comp / free', self::membershipSplit()],
                ['Locations (venues)', number_format($totalLocations)],
                ['Game sessions (all)', number_format($gCount)],
                ['  Completed board games', number_format(count($this->completedGames))],
                ['  Journal recaps queued', number_format(count($this->recapQueue))],
                ['Campaigns (active)', number_format($cCount)],
                ['Reviews (published)', number_format($rCount)],
                ['Follow relationships', number_format($fCount)],
                ['Game participants', number_format($pCount)],
                ['Events (with tables, registrations, announcements)', number_format($this->countOwned('events', 'organizer_id'))],
                ['Teams', number_format($this->countOwned('teams', 'created_by'))],
                ['Notifications', number_format($this->countNotifications())],
                ['Campaign charters / goals / character changes / bulletins', sprintf('%s / %s / %s / %s',
                    number_format($this->countOwnedThrough('session_zero_surveys', 'campaign_id', 'owner_id')),
                    number_format($this->countOwnedThrough('campaign_goals', 'campaign_id', 'owner_id')),
                    number_format($this->countOwnedThrough('character_state_changes', 'campaign_id', 'owner_id')),
                    number_format($this->countOwned('game_bulletins', 'user_id')),
                )],
            ]);

            $this->newLine();
            $this->info('Login: any user with password "'.self::PASSWORD.'"');
            $this->info('Email pattern: firstname.lastname.NNNN@example.org');
            $this->info('Teardown: php artisan demo:teardown');
        }
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * Build the JSON value for the NOT NULL `games.location` column.
     * Looks up the location record to get address and coordinates.
     * Falls back to a minimal structure if location not found.
     */
    private function buildLocationJson(?string $locationId): string
    {
        if ($locationId === null) {
            $json = json_encode(['type' => 'online', 'details' => '']);

            return $json === false ? '{}' : $json;
        }

        // In dry-run mode, we don't have the actual location in DB — use a stub
        if ($this->dryRun) {
            $json = json_encode(['type' => 'physical', 'location_id' => $locationId]);

            return $json === false ? '{}' : $json;
        }

        if (! isset($this->locationCache[$locationId])) {
            $this->locationCache[$locationId] = Location::find($locationId);
        }
        $loc = $this->locationCache[$locationId];

        if ($loc !== null) {
            $json = json_encode([
                'type' => 'physical',
                'address' => trim(($loc->address ?? '').', '.($loc->postal_code ?? '').' '.($loc->city ?? '')),
                'lat' => (float) $loc->latitude,
                'lng' => (float) $loc->longitude,
            ]);

            return $json === false ? '{}' : $json;
        }

        $json = json_encode(['type' => 'physical', 'location_id' => $locationId]);

        return $json === false ? '{}' : $json;
    }

    /**
     * @return array<int, string>
     */
    private function randomVibes(string $type): array
    {
        $keys = $type === 'board' ? self::BOARD_VIBE_KEYS : self::TTRPG_VIBE_KEYS;
        $validValues = VibeFlag::values();
        // Filter to only values that actually exist in the enum
        $pool = array_values(array_intersect($keys, $validValues));
        if (count($pool) < 2) {
            return [];
        }
        $count = random_int(2, min(4, count($pool)));
        $picked = array_map(fn ($k) => $pool[(int) $k], $this->randomKeys($pool, $count));

        return $picked;
    }

    /**
     * Generate varied privacy settings per user.
     * Distributions: bio=70% everyone/30% friends, location=60% everyone/30% friends/10% nobody, etc.
     *
     * @return array<string, mixed>
     */
    private function randomPrivacySettings(): array
    {
        $pick = function (array $weights): string {
            $roll = mt_rand() / mt_getrandmax();
            $cumulative = 0.0;
            foreach ($weights as $value => $threshold) {
                $cumulative += $threshold;
                if ($roll < $cumulative) {
                    return $value;
                }
            }

            return (string) array_key_last($weights);
        };

        return [
            'location' => $pick(['everyone' => 0.60, 'friends' => 0.30, 'nobody' => 0.10]),
            'game_systems' => $pick(['everyone' => 0.40, 'friends' => 0.50, 'nobody' => 0.10]),
            'vibes' => $pick(['everyone' => 0.35, 'friends' => 0.55, 'nobody' => 0.10]),
            'campaigns' => $pick(['everyone' => 0.30, 'friends' => 0.60, 'nobody' => 0.10]),
            'teams' => $pick(['everyone' => 0.25, 'friends' => 0.65, 'nobody' => 0.10]),
            'gm_profile' => $pick(['everyone' => 0.50, 'friends' => 0.40, 'nobody' => 0.10]),
            'bio' => $pick(['everyone' => 0.70, 'friends' => 0.25, 'nobody' => 0.05]),
        ];
    }
}
