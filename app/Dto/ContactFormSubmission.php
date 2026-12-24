<?php

namespace App\Dto;

use App\Services\ContactFormGate;
use App\Services\TicketPayloadRenderer;

/**
 * One public contact-form submission as the bot gate and the ticket's
 * forensic record see it ({@see ContactFormGate}).
 *
 * The controller builds it from the validated request. The gate reads it and
 * nothing else, so the gate has no dependency on the HTTP layer.
 */
class ContactFormSubmission
{
    public function __construct(
        /** The submitter's email address, as validated. */
        public readonly string $email,
        /** Whether the hidden `website` field came back filled — no person fills it. */
        public readonly bool $honeypotFilled,
        /** Epoch seconds at which the form was rendered; null when the field is absent or not an epoch. */
        public readonly ?int $formLoadedAt,
        /** The Turnstile widget token, when the browser produced one. */
        public readonly ?string $turnstileToken,
        public readonly ?string $clientIp,
        public readonly ?string $userAgent,
    ) {}

    /**
     * The submission's forensic record, stored as the ticket's metadata.
     *
     * Flat keys on purpose, and no `schema` key: a schema'd payload replaces
     * the description on the customer ticket view
     * ({@see TicketPayloadRenderer::renderStructured()}), which
     * would hide a guest's own message from them. The admin ticket page lists
     * flat keys as they are.
     *
     * @return array{form: string, submit_ip: string, user_agent: string|null}
     */
    public function metadata(): array
    {
        return [
            'form' => 'contact_page',
            'submit_ip' => $this->clientIp ?? 'unknown',
            'user_agent' => $this->userAgent === null ? null : mb_substr($this->userAgent, 0, 255),
        ];
    }
}
