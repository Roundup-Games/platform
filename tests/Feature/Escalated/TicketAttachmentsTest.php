<?php

use App\Models\User;
use Escalated\Laravel\Enums\TicketPriority;
use Escalated\Laravel\Enums\TicketStatus;
use Escalated\Laravel\Models\Reply;
use Escalated\Laravel\Models\Ticket;
use Escalated\Laravel\Services\AttachmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * An attachment belongs to escalated's own Ticket or Reply, which carry integer
 * keys. The platform's UUID conversion once typed attachments.attachable_id as
 * uuid as well, so a ticket or reply key could neither be stored nor compared
 * there: attaching a file failed, and the pages that eager-load attachments
 * were kept working by editing those eager-loads out of the vendor package
 * after every install. The column is bigint again; these pins hold it to what
 * upstream does with it, on the unedited package.
 */

/**
 * An open ticket of the author and one reply of theirs on it. Model events stay
 * off so the reply's listeners (reads, notifications) do not enter the picture.
 */
function ticketWithReply(User $author): array
{
    $ticket = Ticket::create([
        'requester_type' => (new User)->getMorphClass(),
        'requester_id' => $author->id,
        'status' => TicketStatus::Open->value,
        'subject' => 'A ticket that will carry attachments',
        'description' => 'Attachments are stored against the ticket and against a reply.',
        'priority' => TicketPriority::Medium->value,
    ]);

    $reply = Reply::withoutEvents(fn () => Reply::create([
        'ticket_id' => $ticket->id,
        'author_type' => (new User)->getMorphClass(),
        'author_id' => $author->id,
        'body' => 'A reply that will carry attachments',
    ]));

    return [$ticket, $reply];
}

it('stores an attachment against the key of its ticket and of its reply', function () {
    seedRoles();
    $disk = config('escalated.storage.disk');
    Storage::fake($disk);
    [$ticket, $reply] = ticketWithReply(User::factory()->create(['profile_complete' => true]));

    $service = app(AttachmentService::class);
    $onTicket = $service->storeContent($ticket, 'ticket file', 'ticket.txt', 'text/plain');
    $onReply = $service->storeContent($reply, 'reply file', 'reply.txt', 'text/plain');

    expect($ticket->attachments()->pluck('attachable_id')->all())->toBe([$ticket->getKey()])
        ->and($reply->attachments()->pluck('attachable_id')->all())->toBe([$reply->getKey()]);
    Storage::disk($disk)->assertExists([$onTicket->path, $onReply->path]);
});

it('eager-loads the attachments of tickets and of their replies', function () {
    seedRoles();
    [$ticket, $reply] = ticketWithReply(User::factory()->create(['profile_complete' => true]));

    $attachments = config('escalated.table_prefix').'attachments';
    foreach ([$ticket, $reply] as $owner) {
        DB::table($attachments)->insert([
            'attachable_type' => $owner->getMorphClass(),
            'attachable_id' => $owner->getKey(),
            'filename' => 'notes.txt',
            'original_filename' => 'notes.txt',
            'mime_type' => 'text/plain',
            'size' => 1,
            'disk' => 'public',
            'path' => 'escalated/attachments/notes.txt',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // The shape the ticket pages use: one query that compares attachable_id to integer keys.
    $loaded = Ticket::query()->whereKey($ticket->getKey())->with('attachments', 'replies.attachments')->first();

    expect($loaded->attachments)->toHaveCount(1)
        ->and($loaded->replies->first()->attachments)->toHaveCount(1);
});
