<?php

namespace App\Services;

use Escalated\Laravel\Models\EscalationRule;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\EscalationService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Escalated's rule evaluation with the requester loaded up front.
 *
 * evaluateRules() fetches each rule's tickets bare, then runs the rule's
 * actions; the escalate action fires TicketStatusChanged, whose listener reads
 * $ticket->requester. Loaded one ticket at a time that is a query per
 * escalated ticket, and the command runs every five minutes. Under this app's
 * strict mode it is worse: a lazy load is refused on models hydrated from a
 * result of more than one row, so the escalate action dies whenever a rule
 * matches several tickets. Escalated catches that exception and logs a
 * warning, so the tickets' notifications are lost while everything reports
 * success.
 *
 * This used to be done by editing the vendor package after every install. The
 * command takes the service from the container, and AppServiceProvider binds
 * this class there, so every caller gets it.
 */
final class EscalatedRuleEvaluationService extends EscalationService
{
    /**
     * @return Collection<int, Ticket>
     */
    protected function findMatchingTickets(EscalationRule $rule): Collection
    {
        // Escalated fetches these with Ticket::open()...->get(), an Eloquent
        // collection of tickets; its signature only says "collection".
        /** @var EloquentCollection<int, Ticket> $tickets */
        $tickets = parent::findMatchingTickets($rule);

        return $tickets->load('requester');
    }
}
