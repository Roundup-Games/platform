<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Material Symbols Icon Subset
    |--------------------------------------------------------------------------
    |
    | The complete list of Material Symbols Outlined icon names used across the
    | application. This drives the font subsetting in build-tools/subset-icons.sh,
    | which reduces the font payload from ~1.1 MB (full set) to ~50 KB.
    |
    | When adding new icons, append them here and re-run:
    |   bash build-tools/subset-icons.sh
    | and commit the font with its manifest (material-symbols-subset.icons.json).
    |
    | The build takes its names from "php artisan fonts:audit --list", which
    | reads every icon position the same way the test suite does: an icon
    | used in code but not listed here fails that audit, and an icon listed
    | here but not in the built font fails it too.
    |
    | Icon names use snake_case as defined by Google:
    | https://fonts.google.com/icons?icon.style=Outlined
    |
    | Run `php artisan fonts:audit` to see the audit's findings (it fails when
    | an icon would not render); `--fix` adds the icons that are missing.
    |
    */

    'material_symbols' => [
        // Navigation & UI
        'menu', 'close', 'arrow_back', 'arrow_forward', 'arrow_upward',
        'chevron_right', 'expand_more', 'more_vert', 'open_in_new',
        'arrow_downward',
        'cancel', 'search', 'filter_list', 'tune', 'refresh',

        // Auth & user
        'person', 'person_add', 'person_edit', 'person_play', 'person_remove',
        'person_search', 'people', 'group', 'group_add', 'groups',
        'account_circle', 'account_balance_wallet', 'badge', 'manage_accounts',
        'login', 'logout', 'shield', 'shield_person', 'verified', 'verified_user',

        // Games & discovery
        'casino', 'auto_stories', 'explore', 'explore_off', 'stadium',
        'map', 'location_on', 'location_off', 'my_location', 'edit_location',
        'add_location', 'add_location_alt', 'near_me', 'sports_esports', 'swords',
        'play_circle', 'stop_circle', 'start', 'event', 'event_available',
        'calendar_add_on', 'edit_calendar',
        'circle',
        'event_busy', 'event_note', 'event_seat', 'event_upcoming',
        'calendar_today', 'calendar_month', 'schedule',
        'campaign', 'playlist_add', 'repeat', 'local_fire_department',

        // Game systems & attributes
        'extension', 'category', 'fitness_center', 'straighten',
        'star', 'star_rate', 'emoji_events', 'bolt', 'trending_up',
        'sell', 'signal_cellular_alt', 'target',

        // Social & communication
        'forum', 'chat', 'mail', 'send', 'share', 'content_copy',
        'link', 'link_off', 'add_link',
        'notifications', 'notifications_active', 'notifications_off', 'notifications_paused',
        'rate_review', 'thumb_up', 'thumb_down', 'favorite', 'favorite_border',
        'public', 'contact_support', 'flag',

        // Content & media
        'edit', 'edit_note', 'draw', 'image', 'delete', 'delete_forever', 'description',
        'download', 'upload', 'cloud_upload', 'cloud_done', 'cloud_off',
        'save', 'publish', 'visibility', 'visibility_off',
        'notes', 'menu_book', 'school', 'psychology',
        'theater_comedy', 'mood', 'diversity_3', 'auto_awesome',
        'check', 'check_circle', 'checklist', 'done_all',
        // Combined sign-in page: chooser method mark (kept next to its kin)
        'sync_alt', 'password',
        'add', 'add_circle', 'add_circle_outline', 'add_business',
        'remove', 'push_pin', 'progress_activity',

        // Safety & moderation
        'block', 'pan_tool', 'gavel', 'warning', 'error', 'lock', 'lock_open',
        'task_alt',

        // Settings & prefs
        'settings', 'cookie', 'language', 'translate', 'dark_mode', 'light_mode',
        'routine', 'contract', 'domain', 'business', 'computer', 'shopping_cart', 'payments',
        'install_mobile', 'ios_share', 'info', 'help',
        'monitoring', 'recommend', 'date_range', 'autorenew',
        'volunteer_activism', 'how_to_reg',

        // Badges (M069): registry glyph set + chip markers. Most glyphs
        // were already tracked; these landed with the registry icons.
        'rocket_launch', 'foundation', 'workspace_premium',
        // still_rolling (M069 S05): a named-constructor registry arg,
        // invisible to fonts:audit (MEM1291). guild_linked's 'link' is
        // already tracked with the social icons above.
        'timelapse',

        // Icons only in dynamic PHP code
        'pause_circle', 'search_off', 'inbox', 'code', 'dashboard',

        // Pledge & algorithms pages
        'distance', 'insights',
        'function',   // single-arrow function icon (f866)
        'lightbulb', 'account_tree', 'grid_on',
        'how_to_vote', 'timer', 'support_agent', 'table_rows', // algorithms: attendance + disclosure sections
        'functions',  // sigma-style functions icon (e24a) — distinct from 'function'

        // Social platform icons (from config/platforms.php)
        'alternate_email', 'photo_camera', 'smart_display', 'music_note',
        'cloud', 'card_membership', 'local_cafe', 'games',

        // Tag
        'tag',

        // M047 dashboard icons
        'castle', 'military_tech', 'replay', 'route', 'today', 'waving_hand',

        // Venue picker
        'store', 'storefront', 'pin_drop',

        // Venue detail (M053/S02) — also referenced statically in venue-detail.blade.php
        'history', 'trophy',

        // 2026-10-23 audit: glyphs referenced in code but missing from the
        // subset — replacement surfaces from the session-zero cull (the
        // workspace attention panel and charter cards), charter section
        // art, discovery filters, dashboards, and long-standing gaps.
        'archive', 'celebration', 'confirmation_number', 'curtains',
        'difference', 'edit_document', 'fact_check',
        'festival', 'front_hand', 'handshake', 'history_edu',
        'home_work', 'hourglass_top', 'ink_eraser', 'ink_pen',
        'inventory_2', 'location_city', 'more_horiz',
        'notification_important', 'place', 'policy', 'print',
        'published_with_changes', 'report', 'smart_toy', 'space_dashboard',
        'swap_vert', 'sync', 'sync_problem', 'visibility_lock',
        'science', 'dynamic_feed',
        // 2026-12-07 audit: icons the code uses that were not registered.
        'play_arrow', 'system_update', 'undo',
    ],

    /*
    |--------------------------------------------------------------------------
    | Noto Serif Weight Variants
    |--------------------------------------------------------------------------
    |
    | Only load the weight variants actually used in templates.
    | Audit: font-heading font-bold (700) = 158 instances,
    |        font-heading font-semibold (600) = 131 instances,
    |        font-heading default (400) = ~59 instances,
    |        italic 400 used in some heading contexts.
    |        Weight 800 and italic 700 are NOT used.
    |
    */

    'noto_serif_weights' => '0,400;0,600;0,700;1,400',

    /*
    |--------------------------------------------------------------------------
    | Inter Weight Variants
    |--------------------------------------------------------------------------
    |
    | Inter is the body font. Weights: 400 (regular), 500 (medium), 600 (semibold).
    |
    */

    'inter_weights' => '400;500;600',
];
