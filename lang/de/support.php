<?php
return [
    // Account Support page
    'title_account_support' => 'Konto-Support',
    'description_account_support' => 'Probleme mit Deinem Konto? Sag uns Bescheid, wir helfen Dir weiter.',
    // Billing Support page
    'title_billing_support' => 'Rechnungssupport',
    'description_billing_support' => 'Probleme mit einer Zahlung oder einem Abonnement? Sende ein Ticket und unser Rechnungsteam hilft Dir.',
    // Shared
    'title_need_help' => 'Brauchst Du Hilfe?',
    'content_having_billing_issues' => 'Probleme mit einer Zahlung, Rückerstattung oder einem Abonnement?',
    'content_contact_our_support_team' => 'Probleme mit Deinem Konto? Unser Support-Team kann helfen.',
    'content_billing_help' => 'Rechnungshilfe',
    'content_billing_team_responds' => 'Unser Rechnungsteam antwortet in der Regel innerhalb von 24 Stunden. Dringende Zahlungsprobleme werden vorrangig bearbeitet.',
    'content_need_help_fast' => 'Brauchst Du schnelle Hilfe?',
    'content_account_support_team_responds' => 'Unser Konto-Support-Team antwortet in der Regel innerhalb von 24 Stunden.',
    'content_for_billing_issues_visit_billing' => 'Für Zahlungs- oder Abonnementprobleme besuche die Rechnungssupport-Seite in Deinen Rechnungseinstellungen.',
    // Contact form category
    'field_category' => 'Kategorie',
    'category_general' => 'Allgemeine Anfrage',
    'category_account_recovery' => 'Kontowiederherstellung',
    // Form fields
    'field_issue_type' => 'Problemtyp',
    // Placeholders
    'placeholder_subject' => 'Beschreibe Dein Problem kurz',
    'placeholder_support_issue_description' => 'Bitte beschreibe Dein Problem so detailliert wie möglich…',
    'placeholder_billing_subject' => 'z.B. Zahlung fehlgeschlagen, Rückerstattung, Abonnement-Problem',
    'placeholder_billing_description' => 'Bitte beschreibe Dein Rechnungsproblem mit allen relevanten Transaktionsdetails…',
    // Actions
    'action_submit_ticket' => 'Support-Ticket senden',
    'action_submit_billing_ticket' => 'Rechnungs-Ticket senden',
    'action_contact_support' => 'Support kontaktieren',
    'action_back' => 'Zurück',
    'error_unavailable' => 'Der Support ist derzeit nicht verfügbar. Bitte versuche es später erneut.',
    // Flash messages
    'flash_ticket_submitted' => 'Dein Support-Ticket wurde gesendet. Wir melden uns bald bei Dir!',
    'flash_billing_ticket_submitted' => 'Dein Rechnungs-Ticket wurde gesendet. Unser Rechnungsteam prüft es in Kürze.',
    // Validation
    'validation_subject_required' => 'Bitte gib einen Betreff für Dein Ticket an.',
    'validation_description_required' => 'Bitte beschreibe Dein Problem.',
    'validation_support_description_max' => 'Die Beschreibung muss kürzer als 5000 Zeichen sein.',
    'validation_issue_type_required' => 'Bitte wähle einen Problemtyp.',
    'validation_issue_type_invalid' => 'Der gewählte Problemtyp ist nicht gültig.',
    // Rate limit
    'error_email_rate_limited' => 'Zu viele Nachrichten von dieser Adresse. Bitte versuche es später noch einmal.',
    // Contact form bot check
    'error_bot_check_failed' => 'Wir konnten nicht prüfen, ob Du ein Mensch bist. Bitte versuche es noch einmal.',
    // Guest ticket confirmation mail. This mail never echoes what the
    // submitter wrote — see App\Notifications\GuestTicketConfirmation.
    'subject_contact_confirmation' => 'Wir haben Deine Nachricht erhalten — :reference',
    'body_contact_confirmation_received' => 'Danke, dass Du Dich meldest — Deine Nachricht ist bei unserem Support-Team und wir antworten an diese E-Mail-Adresse.',
    'body_contact_confirmation_reference' => 'Deine Referenz: :reference',
    'body_contact_confirmation_portal' => 'Du kannst Deine Anfrage in unserem Support-Portal mit dieser Referenz und Deiner E-Mail-Adresse nachschlagen.',
    'action_open_support_portal' => 'Support-Portal öffnen',
    'body_contact_confirmation_keep_reference' => 'Hebe diese E-Mail auf, dann hast Du die Referenz griffbereit.',
    // Account issue types
    'field_issue_account_access' => 'Kontozugang',
    'field_issue_login_issue' => 'Anmeldeproblem',
    'field_issue_name_change' => 'Namensänderung',
    'field_issue_email_change' => 'E-Mail-Änderung',
    'field_issue_suspended_account' => 'Gesperrtes Konto',
    'field_issue_data_request' => 'Daten / Export-Anfrage',
    // Billing issue types
    'field_billing_issue_payment' => 'Zahlungsproblem',
    'field_billing_issue_refund' => 'Rückerstattung',
    'field_billing_issue_subscription_change' => 'Abonnementänderung',
    'field_billing_issue_invoice' => 'Rechnungsfrage',
    'field_billing_issue_cancellation' => 'Kündigungsproblem',
];
