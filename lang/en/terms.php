<?php
return [
    'seo_description' => 'The terms and conditions governing your use of the '.config('company.display_name').' platform. Clear, fair, and written in plain language.',
    // ── Introduction ───────────────────────────────────
    'content_terms_intro_1' => 'These Terms of Use ("Terms") govern your access to and use of the '.config('company.display_name').' platform at roundup.games ("Platform"), operated by '.config('company.legal_name').' ("we", "us", "our").',
    'content_terms_intro_2' => 'By creating an account or using the Platform, you agree to these Terms. If you don\'t agree, please don\'t use the Platform.',
    'content_terms_intro_3' => 'We wrote these Terms to be clear and fair. If anything is unclear, feel free to reach out.',
    // ── Eligibility ────────────────────────────────────
    'heading_eligibility' => 'Eligibility',
    'content_eligibility_1' => 'You must be at least 16 years old to use this Platform. If you are under 18, you confirm that a parent or legal guardian has reviewed and agrees to these Terms on your behalf.',
    'content_eligibility_2' => 'By using the Platform, you represent that you meet these requirements.',
    // ── Account ────────────────────────────────────────
    'heading_account' => 'Your Account',
    'content_account_1' => 'You are responsible for keeping your account credentials secure. Notify us immediately if you suspect unauthorized access.',
    'content_account_2' => 'You may not create multiple accounts to circumvent platform rules, evade blocks, or manipulate reputation systems.',
    'heading_account_deletion' => 'Account Deletion',
    'content_account_deletion_1' => 'You can delete your account at any time from your profile settings. Upon deletion:',
    'content_account_deletion_2' => 'Your profile and personal data are removed within 30 days, subject to legal retention requirements.',
    'content_account_deletion_3' => 'Game history and attendance records may be retained in anonymized form to preserve data integrity for other participants.',
    'content_account_deletion_4' => 'An active membership is cancelled at the end of its billing period.',
    // ── Community Conduct ──────────────────────────────
    'heading_community_conduct' => 'Community Conduct',
    'content_conduct_intro' => config('company.display_name').' exists to bring people together around real tables. To keep the community safe and welcoming, all users must:',
    'content_conduct_respect' => 'Treat all members with respect. Harassment, discrimination, hate speech, and threats are strictly prohibited.',
    'content_conduct_honesty' => 'Be honest in your interactions. Do not misrepresent your identity, experience, or intentions.',
    'content_conduct_reliability' => 'Honor your commitments. If you join a game, show up — or cancel with reasonable notice. Persistent no-shows affect your reliability score and may result in restrictions.',
    'content_conduct_safety' => 'Prioritize safety. Report concerns about other users through our reporting tools. We take all reports seriously.',
    'content_conduct_legal' => 'Do not use the Platform for any illegal activities.',
    'content_conduct_enforcement' => 'We reserve the right to suspend or terminate accounts that violate these standards, with or without prior warning depending on severity.',
    // ── Content Ownership ──────────────────────────────
    'heading_content_ownership' => 'Content & Ownership',
    'content_yours' => 'Your content is yours. You retain ownership of everything you post — reviews, game and campaign descriptions, profile information, and messages.',
    'content_license' => 'By posting content on the Platform, you grant us a limited, non-exclusive license to display and distribute that content as needed to provide the Platform\'s services (e.g., showing your review on a game master\'s profile).',
    'content_responsibility' => 'You are responsible for ensuring that content you post does not infringe on anyone else\'s rights.',
    'content_removal' => 'We may remove content that violates these Terms or our community guidelines, and will endeavor to notify you when we do.',
    // ── Venues and campaign charters (M086 / M070): public venue pages follow Location::scopePublicVenuePage; private charter answers are visible to the GM only (lang/en/charter.php) ────────────────────────────────
    'heading_venues' => 'Venues and public venue pages',
    'content_venues_1' => 'A venue is a public place to play — a café, game store or library. Anyone can propose one, and the people who run it can claim its page. We review every proposal and claim; a venue page goes live only once the venue is verified or its claim has been approved.',
    'content_venues_2' => 'If you claim a venue, run it — and tell us when its details change. Never enter a private home as a public venue: the address of a private place is shown only to players whose participation is approved.',
    'heading_charters' => 'Campaign charters',
    'content_charters_1' => 'A campaign charter is an agreement between the people at a table — not with us. By signing one, you agree to what it says: the boundaries, safety tools and table rules the campaign runs on. Stick to it; the others signed on that basis.',
    'content_charters_2' => 'Answers you mark as private in a charter are visible only to you and the Game Master — never to the other participants.',
    // ── Platform License ───────────────────────────────
    'heading_platform_license' => 'Platform License (Open Source)',
    'content_license_1' => config('company.display_name').' is open-source software. The source code is publicly available on GitHub under the applicable open-source license.',
    'content_license_2' => 'Your use of the Platform is governed by these Terms. Your use of the source code is governed by the repository\'s license.',
    'content_license_3' => 'The "'.config('company.display_name').'" name, logo, and branding are not licensed under the open-source license and may not be used without written permission.',
    // ── Subscriptions & Payments ───────────────────────
    'heading_subscriptions' => 'Membership & payments',
    'content_subscriptions_1' => 'Some features require a paid membership. Membership fees are billed through Paddle.com.',
    'content_subscriptions_2' => 'You may cancel your membership at any time. Access continues until the end of the current billing period.',
    'content_subscriptions_3' => 'Refund requests are handled on a case-by-case basis. Contact us at '.config('company.contact.support').'.',
    // ── Events, connected accounts and AI agents: event fees follow RegisterForEvent (online checkout or the organizer's instructions); agent tokens follow McpAbility ────────────────────────────────
    'heading_events' => 'Events, tickets and fees',
    'content_events_1' => 'An Event is run by its organizer. We provide the tools to publish it and manage registrations; we don\'t organize or run the Event itself.',
    'content_events_2' => 'Some Events carry a registration fee, which the organizer sets. It is collected online through our payment provider or, if online payment isn\'t set up for that Event, paid to the organizer as they instruct.',
    'content_events_3' => 'Refunds of registration fees are handled on a case-by-case basis — write to '.config('company.contact.support').'. If an Event is cancelled or you can\'t come, let the organizer know.',
    'heading_connections' => 'Connected accounts and AI agents',
    'content_connections_1' => 'Some features connect your account to a service you already use: Discord, Google (for signing in) and Google Calendar. Those services have their own terms. We exchange only what the feature needs — the details are in our privacy policy.',
    'content_connections_2' => 'You can let an AI assistant act for you by issuing it a personal token in Settings. The assistant acts as you: whatever it does counts as something you did, and you are responsible for it. Give a token only the permissions it needs, and revoke tokens you no longer use.',
    'content_connections_3' => 'Other automated access needs our written permission — with one exception: AI crawlers that follow our llms.txt are welcome.',
    // ── Limitation of Liability ────────────────────────
    'heading_liability' => 'Limitation of Liability',
    'content_liability_1' => config('company.display_name').' is a community platform. We facilitate connections between players and organizers, but we do not organize, run, or supervise individual games or events.',
    'content_liability_2' => 'You join games and events at your own risk. We are not liable for the conduct of other users, the safety of physical venues, or any incidents that occur at in-person events.',
    'content_liability_3' => 'To the fullest extent permitted by German law, our liability for any damages arising from the use of the Platform is limited to cases of gross negligence or intentional misconduct.',
    'content_liability_4' => 'We do not guarantee uninterrupted or error-free operation of the Platform.',
    // ── Privacy ────────────────────────────────────────
    'heading_privacy' => 'Privacy',
    'content_privacy_ref' => 'Your privacy is important to us. Our data practices are described in our :privacy_link.',
    // ── Governing Law ──────────────────────────────────
    'heading_governing_law' => 'Governing Law',
    'content_governing_1' => 'These Terms are governed by the laws of the Federal Republic of Germany.',
    'content_governing_2' => 'Any disputes arising from these Terms shall be resolved in the courts of '.config('company.governing_law.courts_city').', Germany, unless otherwise required by mandatory consumer protection law.',
    // ── Changes ────────────────────────────────────────
    'heading_changes' => 'Changes to These Terms',
    'content_changes_1' => 'We may update these Terms from time to time. When we do, we\'ll update the "Last updated" date and notify you through the Platform.',
    'content_changes_2' => 'Continued use of the Platform after changes take effect constitutes acceptance of the updated Terms.',
    // ── Contact ────────────────────────────────────────
    'content_contact_email' => 'Email: '.config('company.contact.legal'),
];
