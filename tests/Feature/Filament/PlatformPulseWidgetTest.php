<?php

use App\Filament\Resources\TicketResource;
use App\Filament\Widgets\PlatformPulseWidget;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\User;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;

use function Pest\Laravel\actingAs;

//
// Platform pulse: what the platform is right now, for everyone who reaches
// the panel. Each figure follows the rule of the surface it describes.
//
// Parallel workers share one database, so a count over a whole table is
// pinned as what this test added — never as an absolute.
//

beforeEach(function () {
    seedRoles();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('Platform Admin');
    actingAs($this->admin);
    Filament\Facades\Filament::setCurrentPanel('admin');
    Cache::flush();
});

it('counts as open the tickets the ticket queue counts', function () {
    // The queue's own rule, Ticket::open(): everything but resolved and
    // closed — seven statuses, not two.
    $department = Department::factory()->create();
    $before = dashboardStat(PlatformPulseWidget::class, 'Open tickets')['value'];

    foreach ([
        TicketStatus::Open,
        TicketStatus::Open,
        TicketStatus::InProgress,
        TicketStatus::WaitingOnCustomer,
        TicketStatus::WaitingOnAgent,
        TicketStatus::Escalated,
        TicketStatus::Resolved,
        TicketStatus::Closed,
    ] as $status) {
        Ticket::factory()->create(['status' => $status, 'department_id' => $department->id]);
    }

    Cache::flush();
    $stat = dashboardStat(PlatformPulseWidget::class, 'Open tickets');

    // Six of the seven open statuses: open twice, in progress, waiting on
    // customer, waiting on agent, escalated. Resolved and closed are not.
    expect($stat['value'] - $before)->toBe(6)
        ->and($stat['description'])->toBe('support queue · not resolved or closed')
        ->and($stat['url'])->toBe(TicketResource::getUrl('index'));
});

it('does not count a deleted ticket', function () {
    // 2026-12-22: the tile read 56 on a queue holding 0 — every one of them
    // a soft-deleted ticket whose status had stayed "open".
    $before = dashboardStat(PlatformPulseWidget::class, 'Open tickets')['value'];

    Ticket::factory()->count(3)->create()->each->delete();

    Cache::flush();

    expect(dashboardStat(PlatformPulseWidget::class, 'Open tickets')['value'] - $before)->toBe(0);
});

it('shows an agent only the open tickets of their own departments, whatever an admin saw first', function () {
    config(['escalated.visibility' => 'department']);
    $theirs = Department::factory()->create();
    $other = Department::factory()->create();
    Ticket::factory()->count(2)->create(['department_id' => $theirs->id]);
    Ticket::factory()->count(3)->create(['department_id' => $other->id]);

    dashboardStat(PlatformPulseWidget::class, 'Open tickets');

    $agent = User::factory()->create();
    $agent->assignRole('Service Admin');
    $theirs->agents()->attach($agent->getKey());
    actingAs($agent);

    expect(dashboardStat(PlatformPulseWidget::class, 'Open tickets')['value'])->toBe(2);
});

it('counts upcoming public sessions by the rules the public pages use', function () {
    $before = dashboardStat(PlatformPulseWidget::class, 'Upcoming public sessions')['value'];

    Game::factory()->count(2)->create();
    Game::factory()->create(['visibility' => 'private']);
    Game::factory()->create(['status' => 'completed']);
    Game::factory()->create(['status' => 'canceled']);
    Game::factory()->create(['date_time' => now()->subHour()]);

    Cache::flush();

    expect(dashboardStat(PlatformPulseWidget::class, 'Upcoming public sessions')['value'] - $before)->toBe(2);
});

it('counts only public campaigns under a public heading', function () {
    $campaigns = function (): int {
        preg_match('/(\d+) active public campaigns/', (string) dashboardStat(PlatformPulseWidget::class, 'Upcoming public sessions')['description'], $match);

        return (int) ($match[1] ?? -1);
    };
    $before = $campaigns();

    Campaign::factory()->create();
    Campaign::factory()->create(['visibility' => 'protected']);

    Cache::flush();

    expect($campaigns() - $before)->toBe(1);
});

it('shows what is on, the queue, the triage and the catalog — nothing that only repeats another card', function () {
    $stats = dashboardStats(PlatformPulseWidget::class);

    expect(array_column($stats, 'label'))->toBe([
        'Upcoming public sessions',
        'Open tickets',
        'City hub triage',
        'Catalog',
    ])
        ->and(implode(' ', array_map('strval', array_column($stats, 'description'))))->not->toContain('D171');
});

it('leaves a plain count uncoloured', function () {
    // A number of sessions is not a state of health; green says "fine" about
    // something that has no "wrong".
    expect(dashboardStat(PlatformPulseWidget::class, 'Upcoming public sessions')['color'])->toBeNull()
        ->and(dashboardStat(PlatformPulseWidget::class, 'Catalog')['color'])->toBeNull();
});
