<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Published from the framework defaults (Laravel 13) so the app can
    | override messages and attribute names. The uuid line is overridden
    | ("must be a valid UUID" is a developer detail, never user-facing) and
    | validation.attributes swaps raw field names for the labels users
    | actually see on the big forms (create-game, onboarding, event fees).
    |
    */

    'accepted' => 'The :attribute field must be accepted.',
    'accepted_if' => 'The :attribute field must be accepted when :other is :value.',
    'active_url' => 'The :attribute field must be a valid URL.',
    'after' => 'The :attribute field must be a date after :date.',
    'after_or_equal' => 'The :attribute field must be a date after or equal to :date.',
    'alpha' => 'The :attribute field must only contain letters.',
    'alpha_dash' => 'The :attribute field must only contain letters, numbers, dashes, and underscores.',
    'alpha_num' => 'The :attribute field must only contain letters and numbers.',
    'any_of' => 'The :attribute field is invalid.',
    'array' => 'The :attribute field must be a list.',
    'array_keys' => 'The :attribute field must only contain the following keys: :values.',
    'ascii' => 'The :attribute field must only contain single-byte alphanumeric characters and symbols.',
    'base64' => 'The :attribute field must be a valid Base64 string.',
    'before' => 'The :attribute field must be a date before :date.',
    'before_or_equal' => 'The :attribute field must be a date before or equal to :date.',
    'between' => [
        'array' => 'The :attribute field must have between :min and :max items.',
        'file' => 'The :attribute field must be between :min and :max kilobytes.',
        'numeric' => 'The :attribute field must be between :min and :max.',
        'string' => 'The :attribute field must be between :min and :max characters.',
    ],
    'boolean' => 'The :attribute field must be true or false.',
    'can' => 'The :attribute field contains an unauthorized value.',
    'confirmed' => 'The :attribute field confirmation does not match.',
    'contains' => 'The :attribute field is missing a required value.',
    'current_password' => 'The password is incorrect.',
    'date' => 'The :attribute field must be a valid date.',
    'date_equals' => 'The :attribute field must be a date equal to :date.',
    'date_format' => 'The :attribute field must match the format :format.',
    'decimal' => 'The :attribute field must have :decimal decimal places.',
    'declined' => 'The :attribute field must be declined.',
    'declined_if' => 'The :attribute field must be declined when :other is :value.',
    'different' => 'The :attribute field and :other must be different.',
    'digits' => 'The :attribute field must be :digits digits.',
    'digits_between' => 'The :attribute field must be between :min and :max digits.',
    'dimensions' => 'The :attribute field has invalid image dimensions.',
    'distinct' => 'The :attribute field has a duplicate value.',
    'doesnt_contain' => 'The :attribute field must not contain any of the following: :values.',
    'doesnt_end_with' => 'The :attribute field must not end with one of the following: :values.',
    'doesnt_start_with' => 'The :attribute field must not start with one of the following: :values.',
    'email' => 'The :attribute field must be a valid email address.',
    'encoding' => 'The :attribute field must be encoded in :encoding.',
    'ends_with' => 'The :attribute field must end with one of the following: :values.',
    'enum' => 'The selected :attribute is invalid.',
    'exists' => 'The selected :attribute is invalid.',
    'extensions' => 'The :attribute field must have one of the following extensions: :values.',
    'file' => 'The :attribute field must be a file.',
    'filled' => 'The :attribute field must have a value.',
    'gt' => [
        'array' => 'The :attribute field must have more than :value items.',
        'file' => 'The :attribute field must be greater than :value kilobytes.',
        'numeric' => 'The :attribute field must be greater than :value.',
        'string' => 'The :attribute field must be greater than :value characters.',
    ],
    'gte' => [
        'array' => 'The :attribute field must have :value items or more.',
        'file' => 'The :attribute field must be greater than or equal to :value kilobytes.',
        'numeric' => 'The :attribute field must be greater than or equal to :value.',
        'string' => 'The :attribute field must be greater than or equal to :value characters.',
    ],
    'hex_color' => 'The :attribute field must be a valid hexadecimal color.',
    'image' => 'The :attribute field must be an image.',
    'in' => 'The selected :attribute is invalid.',
    'in_array' => 'The :attribute field must exist in :other.',
    'in_array_keys' => 'The :attribute field must contain at least one of the following keys: :values.',
    'integer' => 'The :attribute field must be an integer.',
    'ip' => 'The :attribute field must be a valid IP address.',
    'ipv4' => 'The :attribute field must be a valid IPv4 address.',
    'ipv6' => 'The :attribute field must be a valid IPv6 address.',
    'json' => 'The :attribute field must be a valid JSON string.',
    'list' => 'The :attribute field must be a list.',
    'lowercase' => 'The :attribute field must be lowercase.',
    'lt' => [
        'array' => 'The :attribute field must have less than :value items.',
        'file' => 'The :attribute field must be less than :value kilobytes.',
        'numeric' => 'The :attribute field must be less than :value.',
        'string' => 'The :attribute field must be less than :value characters.',
    ],
    'lte' => [
        'array' => 'The :attribute field must not have more than :value items.',
        'file' => 'The :attribute field must be less than or equal to :value kilobytes.',
        'numeric' => 'The :attribute field must be less than or equal to :value.',
        'string' => 'The :attribute field must be less than or equal to :value characters.',
    ],
    'mac_address' => 'The :attribute field must be a valid MAC address.',
    'max' => [
        'array' => 'The :attribute field must not have more than :max items.',
        'file' => 'The :attribute field must not be greater than :max kilobytes.',
        'numeric' => 'The :attribute field must not be greater than :max.',
        'string' => 'The :attribute field must not be greater than :max characters.',
    ],
    'max_digits' => 'The :attribute field must not have more than :max digits.',
    'mimes' => 'The :attribute field must be a file of type: :values.',
    'mimetypes' => 'The :attribute field must be a file of type: :values.',
    'min' => [
        'array' => 'The :attribute field must have at least :min items.',
        'file' => 'The :attribute field must be at least :min kilobytes.',
        'numeric' => 'The :attribute field must be at least :min.',
        'string' => 'The :attribute field must be at least :min characters.',
    ],
    'min_digits' => 'The :attribute field must have at least :min digits.',
    'missing' => 'The :attribute field must be missing.',
    'missing_if' => 'The :attribute field must be missing when :other is :value.',
    'missing_unless' => 'The :attribute field must be missing unless :other is :value.',
    'missing_with' => 'The :attribute field must be missing when :values is present.',
    'missing_with_all' => 'The :attribute field must be missing when :values are present.',
    'multiple_of' => 'The :attribute field must be a multiple of :value.',
    'not_in' => 'The selected :attribute is invalid.',
    'not_regex' => 'The :attribute field format is invalid.',
    'numeric' => 'The :attribute field must be a number.',
    'password' => [
        'letters' => 'The :attribute field must contain at least one letter.',
        'mixed' => 'The :attribute field must contain at least one uppercase and one lowercase letter.',
        'numbers' => 'The :attribute field must contain at least one number.',
        'symbols' => 'The :attribute field must contain at least one symbol.',
        'uncompromised' => 'The given :attribute has appeared in a data leak. Please choose a different :attribute.',
    ],
    'present' => 'The :attribute field must be present.',
    'present_if' => 'The :attribute field must be present when :other is :value.',
    'present_unless' => 'The :attribute field must be present unless :other is :value.',
    'present_with' => 'The :attribute field must be present when :values is present.',
    'present_with_all' => 'The :attribute field must be present when :values are present.',
    'prohibited' => 'The :attribute field is prohibited.',
    'prohibited_if' => 'The :attribute field is prohibited when :other is :value.',
    'prohibited_if_accepted' => 'The :attribute field is prohibited when :other is accepted.',
    'prohibited_if_declined' => 'The :attribute field is prohibited when :other is declined.',
    'prohibited_unless' => 'The :attribute field is prohibited unless :other is in :values.',
    'prohibits' => 'The :attribute field prohibits :other from being present.',
    'regex' => 'The :attribute field format is invalid.',
    'required' => 'The :attribute field is required.',
    'required_array_keys' => 'The :attribute field must contain entries for: :values.',
    'required_if' => 'The :attribute field is required when :other is :value.',
    'required_if_accepted' => 'The :attribute field is required when :other is accepted.',
    'required_if_declined' => 'The :attribute field is required when :other is declined.',
    'required_unless' => 'The :attribute field is required unless :other is in :values.',
    'required_with' => 'The :attribute field is required when :values is present.',
    'required_with_all' => 'The :attribute field is required when :values are present.',
    'required_without' => 'The :attribute field is required when :values is not present.',
    'required_without_all' => 'The :attribute field is required when none of :values are present.',
    'same' => 'The :attribute field must match :other.',
    'size' => [
        'array' => 'The :attribute field must contain :size items.',
        'file' => 'The :attribute field must be :size kilobytes.',
        'numeric' => 'The :attribute field must be :size.',
        'string' => 'The :attribute field must be :size characters.',
    ],
    'starts_with' => 'The :attribute field must start with one of the following: :values.',
    'string' => 'The :attribute field must be a string.',
    'timezone' => 'The :attribute field must be a valid timezone.',
    'unique' => 'The :attribute has already been taken.',
    'uploaded' => 'The :attribute failed to upload.',
    'uppercase' => 'The :attribute field must be uppercase.',
    'url' => 'The :attribute field must be a valid URL.',
    'ulid' => 'The :attribute field must be a valid ULID.',
    'uuid' => 'The selected :attribute is invalid.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Attribute-specific rule overrides. The game-system picker submits an
    | array of UUIDs; a UUID failure there means "your selection is broken",
    | not "learn what a UUID is".
    |
    */

    'custom' => [
        'game_systems.*' => [
            'uuid' => 'Choose at least one game system.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | Friendly display names for the big forms. Keep these generic where a
    | field name is shared across forms (name, description) and specific
    | where it is unique (date_time, game_systems, fee fields). Values
    | should match the label the user sees on the form.
    |
    */

    'attributes' => [
        // Auth forms
        'email' => 'Email address',
        'password' => 'Password',
        'current_password' => 'Current password',

        // Create-game / session form
        'name' => 'Name',
        'description' => 'Description',
        'date_time' => 'Date & time',
        'signup_cutoff_at' => 'Signup cutoff',
        'min_players' => 'Minimum players',
        'max_players' => 'Maximum players',
        'game_system_id' => 'Game system',
        'game_systems' => 'Game systems',
        'game_systems.*' => 'Game systems',
        'expected_duration' => 'Expected duration',
        'price' => 'Price',
        'language' => 'Language',

        // Onboarding (CompleteProfile)
        'city' => 'City',
        'gender' => 'Gender',
        'pronouns' => 'Pronouns',
        'phone' => 'Phone number',
        'slug' => 'Username',
        'favoriteGameSystemIds' => 'Favorite game systems',
        'favoriteGameSystemIds.*' => 'Favorite game systems',

        // Event organizer forms (fees & contact)
        'max_participants' => 'Max participants',
        'individual_registration_fee' => 'Individual registration fee',
        'early_bird_discount' => 'Early Bird Discount',
        'early_bird_deadline' => 'Early Bird Deadline',
        'contact_email' => 'Contact email',
        'contact_phone' => 'Contact phone',

        'title' => 'Charter title',
        'amendmentChangelog' => __('charter.field_amendment_changelog_label'),

        // Charter composer (M070): validation messages must name the
        // field labels players see on screen, never the dot paths.
        // Values mirror the charter.* labels (kept literal: the i18n
        // checker cannot resolve __() calls inside lang files).
        'title' => 'Charter title',

        'content.overview.pitch' => 'Pitch',
        'content.overview.system_notes' => 'System, edition & allowed supplements',
        'content.overview.tone_serious_lighthearted' => 'Serious ↔ Lighthearted',
        'content.overview.tone_gritty_heroic' => 'Gritty ↔ Heroic',
        'content.overview.tone_political_dungeon' => 'Political ↔ Dungeon crawl',
        'content.overview.themes' => 'Themes',
        'content.overview.themes.*' => 'Themes',
        'content.overview.expected_shape' => 'Expected shape',
        'content.overview.table_size' => 'Table size',
        'content.overview.may_add_players' => 'We may add players later',

        'content.boundaries.lines_categories' => 'Categories',
        'content.boundaries.lines_categories.*' => 'Categories',
        'content.boundaries.veils_categories' => 'Categories',
        'content.boundaries.veils_categories.*' => 'Categories',
        'content.boundaries.lines_text' => 'In our own words',
        'content.boundaries.veils_text' => 'In our own words',
        'content.boundaries.intro_note' => 'Intro note for your players',

        'content.safety.tools' => 'Tools adopted',
        'content.safety.tools.*' => 'Tools adopted',
        'content.safety.custom_note' => 'Custom tool note',
        'content.safety.signal_how' => 'How to signal at this table',
        'content.safety.revisit' => 'Revisit cadence',
        'content.safety.open_door' => 'Open Door in effect',

        'content.policies.pvp' => 'Player-versus-player',
        'content.policies.character_death' => 'Character death',
        'content.policies.advancement' => 'Advancement',
        'content.policies.loot_policy' => 'Loot & treasure policy',
        'content.policies.homebrew' => 'Homebrew & third-party content',
        'content.policies.etiquette' => 'Table etiquette',
        'content.policies.etiquette.*' => 'Table etiquette',
        'content.policies.etiquette_text' => 'More etiquette in our own words',

        'content.ai_tools.ai_prep' => 'AI-generated content in prep',
        'content.ai_tools.ai_transcription' => 'AI note-taking & transcription',
        'content.ai_tools.dice' => 'Dice',
        'content.ai_tools.sheets' => 'Character sheets & reference tools',
        'content.ai_tools.photography' => 'Photography of the table & miniatures',
        'content.ai_tools.recording' => 'Audio/video recording',
        'content.ai_tools.custom_clause' => 'Custom clause',

        'content.logistics.venue_mode' => 'Venue',
        'content.logistics.location_id' => 'Play location',
        'content.logistics.venue_access_notes' => 'Venue accessibility notes',
        'content.logistics.food_drink' => 'Food & drink',
        'content.logistics.travel_notes' => 'Travel & arrival',
        'content.logistics.cadence' => 'Session cadence',
        'content.logistics.session_length' => 'Session length',
        'content.logistics.session_length_other' => 'Other session length',
        'content.logistics.attendance_note' => 'Attendance expectation',
        'content.logistics.max_missed_sessions' => 'Missed-session limit',
        'content.logistics.absence_notice' => 'Absence notice',
        'content.logistics.missing_player' => 'When a player is missing',
        'content.logistics.comms' => 'Communication channel',
        'content.logistics.comms.*' => 'Communication channel',
        'content.logistics.comms_other' => 'Other channel',

        'content.character.build_constraints' => 'Build constraints',
        'content.character.backstory_requested' => 'Backstory hooks requested',
        'content.character.backstory_guidance' => 'Backstory guidance',

        // Venue picker: a typed place's parts are judged where the host types them
        'place_address' => 'Address',
        'place_city' => 'City',
        'edit_place_address' => 'Address',
        'edit_place_city' => 'City',

        'amendmentChangelog' => 'Changelog',
    ],

];
