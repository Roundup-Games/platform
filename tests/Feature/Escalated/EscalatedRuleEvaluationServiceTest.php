<?php

use App\Models\User;
use App\Services\EscalatedRuleEvaluationService;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\EscalationRule;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\EscalationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;

/*
 * Escalated evaluates its escalation rules on the tickets it fetched bare, then
 * runs each rule's actions; the escalate action fires TicketStatusChanged, whose
 * listener reads $ticket->requester. Loaded one ticket at a time that is a
 * requester query per escalated ticket — the command runs every five minutes —
 * and under this app's strict mode (lazy loading refused outside production) the
 * action dies on every ticket of a result that holds more than one. Escalated
 * catches that exception and logs a warning, so nothing fails anywhere while the
 * tickets' notifications are lost. The requester used to be eager-loaded by
 * editing the vendor package after every install;
 * App\Services\EscalatedRuleEvaluationService carries that now. These pins keep
 * it wired and effective.
 */

/**
 * An open ticket two hours old, in a department whose single rule escalates
 * every ticket older than an hour and raises its priority. Call it once per
 * ticket: the rule must match several, because strict mode flags a lazy load
 * only on models hydrated from a result set of more than one row — a rule
 * matching a single ticket lazy-loads its requester without a word.
 */
function agedTicketUnderEscalationRule(User $reporter): Ticket
{
    $department = Department::firstOrCreate(
        ['name' => 'Rule evaluation'],
        ['description' => 'Escalation rule evaluation'],
    );

    EscalationRule::firstOrCreate(['name' => 'Escalate anything an hour old'], [
        'name' => 'Escalate anything an hour old',
        'description' => 'Escalates every ticket of the department older than an hour',
        'trigger_type' => 'time_based',
        'category' => 'Rule evaluation',
        'conditions' => [
            ['field' => 'department_id', 'value' => $department->id],
            ['field' => 'age_hours', 'value' => 1],
        ],
        'actions' => [
            ['type' => 'escalate'],
            ['type' => 'change_priority', 'value' => 'urgent'],
        ],
        'is_active' => true,
        'order' => 1,
    ]);

    $ticket = Ticket::create([
        'requester_type' => (new User)->getMorphClass(),
        'requester_id' => $reporter->id,
        'status' => TicketStatus::Open->value,
        'department_id' => $department->id,
        'subject' => 'Two hours old',
        'description' => 'Older than the rule cares about.',
        'priority' => TicketPriority::Medium->value,
    ]);
    $ticket->updateQuietly(['created_at' => now()->subHours(2)]);

    return $ticket;
}

it('resolves escalated rule evaluation through the app service', function () {
    expect(app(EscalationService::class))->toBeInstanceOf(EscalatedRuleEvaluationService::class);
});

it('escalates several tickets under an active rule without lazy-loading their requesters', function () {
    seedRoles();
    $reporter = User::factory()->create(['profile_complete' => true]);
    $tickets = collect(range(1, 3))->map(fn () => agedTicketUnderEscalationRule($reporter));

    // Strict mode reports a lazy load the moment it is refused. Reading that
    // report names the model and the relation whatever else the run logs: the
    // log is the environment's (CI has no VAPID keys, so the first push logs
    // one warning), and Escalated's own wording is not this app's to pin.
    $lazyLoads = [];
    Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation, LazyLoadingViolationException $exception) use (&$lazyLoads): void {
        if (! $model->exists || $model->wasRecentlyCreated) {
            return;
        }

        $lazyLoads[] = $model::class.'.'.$relation;

        throw $exception;
    });

    try {
        $this->artisan('escalated:evaluate-escalations')
            ->expectsOutputToContain('3 tickets affected')
            ->assertSuccessful();
    } finally {
        Model::handleLazyLoadingViolationUsing(null);
    }

    foreach (Ticket::query()->whereKey($tickets->pluck('id'))->get() as $ticket) {
        expect($ticket->status)->toBe(TicketStatus::Escalated);
        expect($ticket->priority)->toBe(TicketPriority::Urgent);
    }

    expect($lazyLoads)->toBe([]);
});
