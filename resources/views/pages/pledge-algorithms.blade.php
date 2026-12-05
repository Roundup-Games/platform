<x-public-layout>

    {{-- Advertise this page's hand-authored /en/our-pledge/algorithms.md mirror (M078/S04/T02). --}}
    @push('head-links')
        @include('markdown.partials.alternate-link', ['page' => 'our-pledge/algorithms'])
    @endpush

    {{-- ── Hero ─────────────────────────────────────────────── --}}
    <section class="relative bg-primary text-on-primary overflow-hidden">
        <div class="absolute inset-0 opacity-10">
            <div class="absolute top-0 right-0 w-72 h-72 bg-on-primary rounded-full -translate-y-1/2 translate-x-1/3"></div>
            <div class="absolute bottom-0 left-0 w-56 h-56 bg-on-primary rounded-full translate-y-1/2 -translate-x-1/3"></div>
        </div>
        <div class="relative max-w-6xl mx-auto px-4 sm:px-6 py-20 sm:py-28 lg:py-32 text-center">
            <h1 class="text-4xl sm:text-5xl lg:text-6xl font-heading font-bold tracking-tight leading-tight">
                {{ __('pages.content_commitment_algorithms_title') }}
            </h1>
            <p class="mt-6 text-lg sm:text-xl text-on-primary/80 max-w-2xl mx-auto leading-relaxed">
                {{ __('pages.content_pledge_algo_hero_subtitle') }}
            </p>
        </div>
    </section>

    {{-- ── Intro ─────────────────────────────────────────────── --}}
    <section class="py-16 sm:py-20 bg-surface">
        <div class="max-w-3xl mx-auto px-4 sm:px-6">
            <p class="text-on-surface-variant text-lg leading-relaxed mb-6">
                {{ __('pages.content_pledge_algo_intro_1') }}
            </p>
            <p class="text-on-surface-variant text-lg leading-relaxed mb-6">
                {{ __('pages.content_pledge_algo_intro_2') }}
            </p>
            <p class="text-on-surface-variant text-lg leading-relaxed">
                {{ __('pages.content_pledge_algo_intro_3') }}
            </p>
        </div>
    </section>

    {{-- ── Table of Contents ─────────────────────────────────── --}}
    <section class="py-12 sm:py-16 bg-surface-container-low">
        <div class="max-w-3xl mx-auto px-4 sm:px-6">
            <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface mb-6 text-center">
                {{ __('pages.content_pledge_algo_toc_heading') }}
            </h2>
            <nav aria-label="{{ __('pages.content_pledge_algo_toc_heading') }}">
                <ol class="space-y-3 max-w-xl mx-auto">
                    <li>
                        <a href="#reliability-score" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">verified_user</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_reliability') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#attendance-resolution" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">how_to_vote</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_attendance') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#gm-ratings" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">star_rate</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_gm') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#people-discovery" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">people</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_people') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#session-recommendations" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">recommend</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_session') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#proximity-engine" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">distance</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_proximity') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#home-areas-places" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">push_pin</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_areas') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#location-disclosure" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">location_on</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_disclosure') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#trending" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">trending_up</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_trending') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                    <li>
                        <a href="#platform-score" class="flex items-center gap-3 group">
                            <span class="material-symbols-outlined text-primary text-xl" aria-hidden="true">insights</span>
                            <span class="text-on-surface group-hover:text-primary transition-colors font-medium">{{ __('pages.heading_pledge_algo_platform') }}</span>
                            <span class="material-symbols-outlined text-on-surface-variant text-base ml-auto group-hover:translate-x-1 transition-transform" aria-hidden="true">arrow_forward</span>
                        </a>
                    </li>
                </ol>
            </nav>
        </div>
    </section>

    {{-- ══════════════════════════════════════════════════════════
        ALGORITHM SECTIONS
        ══════════════════════════════════════════════════════════ --}}

    {{-- ── 1. Player Reliability Score ───────────────────────── --}}
    <section id="reliability-score" class="py-16 sm:py-20 bg-surface scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">verified_user</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_reliability') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_reliability_explanation') }}
            </p>

            {{-- Formula Block --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">function</span>
                    {{ __('pages.content_how_it_works') }}
                </h3>
                <div class="font-mono text-sm text-on-surface-variant bg-surface-container-lowest rounded-lg p-4 overflow-x-auto mb-4">
                    <p class="mb-2">Score = (weighted_sum / game_count) &times; 100</p>
                    <p class="mb-2">{{ __('pages.content_pledge_algo_reliability_formula_clamped') }}</p>
                </div>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_reliability_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('common.content_status') }}</th>
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_table_player_weight') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_table_host_weight') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('attendance.status_attended') }}</td>
                            <td class="py-2 pr-4 font-mono">+1.0</td>
                            <td class="py-2 font-mono">+1.0</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_status_late_cancel') }}</td>
                            <td class="py-2 pr-4 font-mono">&minus;0.3</td>
                            <td class="py-2 font-mono text-error">&minus;1.2</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_status_no_show') }}</td>
                            <td class="py-2 pr-4 font-mono">&minus;1.0</td>
                            <td class="py-2 font-mono text-error">&minus;1.5</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('attendance.status_excused') }}</td>
                            <td class="py-2 pr-4 font-mono">0.0</td>
                            <td class="py-2 font-mono">0.0</td>
                        </tr>
                        <tr>
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_status_cancelled_early') }}</td>
                            <td class="py-2 pr-4 font-mono">0.0</td>
                            <td class="py-2 font-mono">0.0</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {{-- Tier Classification --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">category</span>
                    {{ __('pages.content_pledge_algo_tier_heading') }}
                </h3>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="text-center p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-primary text-lg mb-1">{{ __('profile.label_reliability_tier_reliable') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_tier_reliable_desc') }}</p>
                    </div>
                    <div class="text-center p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-on-surface text-lg mb-1">{{ __('common.status_active') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_tier_active_desc') }}</p>
                    </div>
                    <div class="text-center p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-on-surface-variant text-lg mb-1">{{ __('profile.label_reliability_tier_newcomer') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_tier_newcomer_desc') }}</p>
                    </div>
                </div>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_reliability_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_reliability_design_2') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_reliability_design_3') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Link --}}
            <div class="text-center">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/ReliabilityScoreService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_reliability') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 2. Attendance Resolution ─────────────────────────── --}}
    <section id="attendance-resolution" class="py-16 sm:py-20 bg-surface-container-low scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">how_to_vote</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_attendance') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_attendance_explanation') }}
            </p>

            {{-- Resolution Methods --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">schedule</span>
                    {{ __('pages.content_pledge_algo_attendance_methods_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">bolt</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_method_early') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_method_early_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">timer</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_method_timeout') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_method_timeout_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">support_agent</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_method_manual') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_method_manual_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Decision Steps --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">account_tree</span>
                    {{ __('pages.content_pledge_algo_attendance_decision_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_step_gate') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_step_gate_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_step_excused') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_step_excused_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">3</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_step_majority') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_step_majority_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">4</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_attendance_step_default') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_attendance_step_default_desc') }}</p>
                        </div>
                    </div>
                </div>
                <div class="mt-4 p-3 bg-surface-container-lowest rounded-lg">
                    <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_attendance_timing') }}</p>
                </div>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_attendance_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_attendance_design_2') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_attendance_design_3') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Link --}}
            <div class="text-center">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/AttendanceResolutionService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_attendance') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 3. GM Ratings & Reviews ───────────────────────────── --}}
    <section id="gm-ratings" class="py-16 sm:py-20 bg-surface-container-low scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">star_rate</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_gm') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_gm_explanation') }}
            </p>

            {{-- Formula Block --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">function</span>
                    {{ __('pages.content_how_it_works') }}
                </h3>
                <div class="font-mono text-sm text-on-surface-variant bg-surface-container-lowest rounded-lg p-4 overflow-x-auto mb-4">
                    <p class="mb-2">{{ __('pages.content_pledge_algo_gm_formula_avg') }}</p>
                    <p class="mb-2">{{ __('pages.content_pledge_algo_gm_formula_count') }}</p>
                    <p>{{ __('pages.content_pledge_algo_gm_formula_badges') }}</p>
                </div>
                <p class="text-sm text-on-surface-variant">
                    {{ __('pages.content_pledge_algo_gm_formula_note') }}
                </p>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_gm_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_gm_design_2') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Link --}}
            <div class="text-center">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/ReviewAggregateService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_gm') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 4. People Discovery ────────────────────────────────── --}}
    <section id="people-discovery" class="py-16 sm:py-20 bg-surface scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">people</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_people') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_people_explanation') }}
            </p>

            {{-- Pipeline Diagram --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">account_tree</span>
                    {{ __('pages.content_pledge_algo_people_pipeline_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_people_pipeline_1') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_people_pipeline_1_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_people_pipeline_2') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_people_pipeline_2_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">3</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_people_pipeline_3') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_people_pipeline_3_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">4</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_people_pipeline_4') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_people_pipeline_4_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">5</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_people_pipeline_5') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_people_pipeline_5_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Formula Block --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">function</span>
                    {{ __('pages.content_how_it_works') }}
                </h3>
                <div class="font-mono text-sm text-on-surface-variant bg-surface-container-lowest rounded-lg p-4 overflow-x-auto mb-4">
                    <p class="mb-2">{{ __('pages.content_pledge_algo_people_formula_taste') }}</p>
                    <p class="mb-2">&nbsp;&nbsp;{{ __('pages.content_pledge_algo_people_formula_note') }}</p>
                    <p class="mb-2">{{ __('pages.content_pledge_algo_people_formula_social') }}</p>
                    <p class="mb-3">{{ __('pages.content_pledge_algo_people_formula_composite') }}</p>
                    <p class="mb-1">&nbsp;&nbsp;if taste &amp; social: score = taste &times; 0.7 + social &times; 0.3</p>
                    <p class="mb-1">&nbsp;&nbsp;if taste only: score = taste</p>
                    <p>&nbsp;&nbsp;if social only: score = social</p>
                </div>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_people_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_table_component') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_table_weight_both') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_taste_similarity') }}</td>
                            <td class="py-2 font-mono">0.7</td>
                        </tr>
                        <tr>
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_social_overlap') }}</td>
                            <td class="py-2 font-mono">0.3</td>
                        </tr>
                    </tbody>
                </table>
                <p class="text-xs text-on-surface-variant mt-3 italic">{{ __('pages.content_pledge_algo_single_signal_note') }}</p>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_people_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_people_design_2') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_people_design_3') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Links --}}
            <div class="text-center flex flex-wrap justify-center gap-3">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/PeopleDiscoveryService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_people') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/ProfileVisibilityResolver.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_visibility') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 5. Session Recommendations ─────────────────────────── --}}
    <section id="session-recommendations" class="py-16 sm:py-20 bg-surface-container-low scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">recommend</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_session') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_session_explanation') }}
            </p>

            {{-- Two-Query Approach --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">account_tree</span>
                    {{ __('pages.content_pledge_algo_session_two_query_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_session_query_boosted') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_session_query_boosted_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_session_query_fallback') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_session_query_fallback_desc') }}</p>
                        </div>
                    </div>
                </div>
                <div class="mt-4 p-3 bg-surface-container-lowest rounded-lg">
                    <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_session_dedup') }}</p>
                </div>
            </div>

            {{-- Formula Block --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">function</span>
                    {{ __('pages.content_pledge_algo_preference_resolution_heading') }}
                </h3>
                <div class="font-mono text-sm text-on-surface-variant bg-surface-container-lowest rounded-lg p-4 overflow-x-auto mb-4">
                    <p class="mb-2">{{ __('pages.content_pledge_algo_session_formula_allowed') }}</p>
                    <p class="mb-2">{{ __('pages.content_pledge_algo_session_formula_boosted') }}</p>
                    <p>{{ __('pages.content_pledge_algo_session_formula_fallback') }}</p>
                </div>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_session_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_table_rule') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_table_behavior') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_rule_base_favorited') }}</td>
                            <td class="py-2">{!! __('pages.content_pledge_algo_rule_base_favorited_behavior') !!}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_rule_explicit_avoid') }}</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_rule_explicit_avoid_behavior') }}</td>
                        </tr>
                        <tr>
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_rule_vibe_exclusivity') }}</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_rule_vibe_exclusivity_behavior') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_session_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_session_design_2') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_session_design_3') }}</span>
                    </li>
                </ul>
            </div>

            {{-- Gatherings info --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-3 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">groups</span>
                    {{ __('pages.content_pledge_algo_session_gatherings_heading') }}
                </h3>
                <p class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_session_gatherings_body') }}</p>
            </div>

            {{-- GitHub Links --}}
            <div class="text-center flex flex-wrap justify-center gap-3">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/DiscoveryQueryService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_discovery') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/UserPreferenceResolver.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_preferences') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 6. Proximity Engine (Haversine) ─────────────────────── --}}
    <section id="proximity-engine" class="py-16 sm:py-20 bg-surface scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">distance</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_proximity') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_proximity_explanation') }}
            </p>

            {{-- Two-Phase Approach --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">account_tree</span>
                    {{ __('pages.content_pledge_algo_proximity_two_phase_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_proximity_phase_1') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_proximity_phase_1_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_proximity_phase_2') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_proximity_phase_2_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Haversine Formula --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">function</span>
                    {{ __('pages.content_how_it_works') }}
                </h3>
                <div class="font-mono text-sm text-on-surface-variant bg-surface-container-lowest rounded-lg p-4 overflow-x-auto mb-4">
                    <p class="mb-2">d = 2R &times; arcsin(&radic;(</p>
                    <p class="mb-1">&nbsp;&nbsp;sin&sup2;(&Delta;lat / 2) +</p>
                    <p class="mb-1">&nbsp;&nbsp;cos(lat&#8321;) &times; cos(lat&#8322;) &times; sin&sup2;(&Delta;lng / 2)</p>
                    <p>))</p>
                </div>
                <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_haversine_radius') }}</p>
            </div>

            {{-- Geohash Tile System --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">grid_on</span>
                    {{ __('pages.content_pledge_algo_proximity_geohash') }}
                </h3>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_proximity_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_table_precision') }}</th>
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_table_approx_size') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_table_use') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                                                <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4 font-mono">{{ __('pages.content_pledge_algo_geohash_chars', ['count' => 3]) }}</td>
                            <td class="py-2 pr-4">~156km &times; 156km</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_geohash_region') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4 font-mono">{{ __('pages.content_pledge_algo_geohash_chars', ['count' => 4]) }}</td>
                            <td class="py-2 pr-4">~19.5km &times; 39km</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_geohash_tile') }}</td>
                        </tr>
                        <tr class="">
                            <td class="py-2 pr-4 font-mono">{{ __('pages.content_pledge_algo_geohash_chars', ['count' => 5]) }}</td>
                            <td class="py-2 pr-4">~4.9km &times; 4.9km</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_geohash_cell') }}</td>
                        </tr>
                    </tbody>
                </table>
                <p class="text-xs text-on-surface-variant mt-3 italic">{{ __('pages.content_pledge_algo_proximity_caching') }}</p>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_proximity_design_1') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Links --}}
            <div class="text-center flex flex-wrap justify-center gap-3">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/ProximityQuery.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_proximity') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/Geohash.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_geohash') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 7. Home Areas and Places (M086) ─────────────────────── --}}
    {{-- Figures below are pinned in lang/en|de/pages.php (content_pledge_algo_areas_*):
         keep them in step with HomeAreaService (geohash-5 cell), GeocodingService
         (30-day cache, one request per second, five candidates),
         GuestLocationRateLimiter (ten typed city searches a minute),
         PruneOrphanLocations (24-hour grace period), the name-match threshold
         (CityRegistryService::searchByName, 0.35) and HomeAreaHint (eight hubs
         on the area screen's list). --}}
    <section id="home-areas-places" class="py-16 sm:py-20 bg-surface scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">push_pin</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_areas') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_areas_explanation') }}
            </p>

            {{-- How your area is found --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">account_tree</span>
                    {{ __('pages.content_pledge_algo_areas_area_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_area_1') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_area_1_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_area_2') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_area_2_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">3</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_area_3') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_area_3_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">4</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_area_4') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_area_4_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">5</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_area_5') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_area_5_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">6</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_area_6') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_area_6_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- How a hub is suggested --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">my_location</span>
                    {{ __('pages.content_pledge_algo_areas_suggest_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_suggest_1') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_suggest_1_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_suggest_2') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_suggest_2_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- How a place becomes one entry --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">near_me</span>
                    {{ __('pages.content_pledge_algo_areas_place_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">1</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_place_1') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_place_1_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">2</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_place_2') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_place_2_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">3</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_place_3') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_place_3_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="inline-flex items-center justify-center w-7 h-7 bg-primary/10 rounded-full text-primary text-sm font-bold shrink-0">4</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_areas_place_4') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_areas_place_4_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Budgets and limits --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">table_rows</span>
                    {{ __('pages.content_pledge_algo_areas_limits_heading') }}
                </h3>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_areas_limits_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_trending_table_parameter') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_trending_table_value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_cell') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_cell_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_cache') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_cache_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_rate') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_rate_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_searches') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_searches_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_similarity') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_similarity_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_suggestions') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_suggestions_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_candidates') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_candidates_value') }}</td>
                        </tr>
                        <tr class="">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_areas_limit_prune') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_areas_limit_prune_value') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_areas_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_areas_design_2') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_areas_design_3') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_areas_design_4') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_areas_design_5') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Links --}}
            <div class="text-center flex flex-wrap justify-center gap-3">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/HomeAreaService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_home_area') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/HomeAreaHint.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_home_area_hint') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/VenueIntakeService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_venue_intake') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/CityRegistryService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_city_registry') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/CityAliasService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_city_aliases') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Console/Commands/PruneOrphanLocations.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_orphan_prune') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 8. Location Disclosure & Privacy ────────────────────── --}}
    <section id="location-disclosure" class="py-16 sm:py-20 bg-surface-container-low scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">location_on</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_disclosure') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_disclosure_explanation') }}
            </p>

            {{-- Address Rungs --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">tune</span>
                    {{ __('pages.content_pledge_algo_disclosure_rungs_heading') }}
                </h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-on-surface text-sm mb-1">{{ __('pages.content_pledge_algo_disclosure_rung_exact') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_disclosure_rung_exact_desc') }}</p>
                    </div>
                    <div class="p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-on-surface text-sm mb-1">{{ __('location.field_city') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_disclosure_rung_city_desc') }}</p>
                    </div>
                    <div class="p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-on-surface text-sm mb-1">{{ __('pages.content_pledge_algo_disclosure_rung_area') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_disclosure_rung_area_desc') }}</p>
                    </div>
                    <div class="p-4 bg-surface-container-lowest rounded-lg">
                        <div class="font-heading font-bold text-on-surface-variant text-sm mb-1">{{ __('campaigns.field_none') }}</div>
                        <p class="text-sm text-on-surface-variant">{{ __('pages.content_pledge_algo_disclosure_rung_none_desc') }}</p>
                    </div>
                </div>
            </div>

            {{-- Decision Matrix --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">table_rows</span>
                    {{ __('pages.content_pledge_algo_disclosure_matrix_heading') }}
                </h3>
                <table class="w-full text-sm text-on-surface-variant">
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_disclosure_table_relationship') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_disclosure_table_address') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_disclosure_rel_owner') }}</td>
                            <td class="py-2 font-mono text-primary">{{ __('pages.content_pledge_algo_disclosure_rung_exact') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_disclosure_rel_friend') }}</td>
                            <td class="py-2 font-mono">{{ __('location.field_city') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_disclosure_rel_stranger') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_disclosure_rung_area') }}</td>
                        </tr>
                        <tr>
                            <td class="py-2 pr-4">{{ __('people.content_blocked_tab') }}</td>
                            <td class="py-2 font-mono text-on-surface-variant">{{ __('campaigns.field_none') }}</td>
                        </tr>
                    </tbody>
                </table>
                <p class="text-sm text-on-surface-variant mt-4 leading-relaxed">{{ __('pages.content_pledge_algo_disclosure_public_note') }}</p>
            </div>

            {{-- Distance Display --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">straighten</span>
                    {{ __('pages.content_pledge_algo_disclosure_distance_heading') }}
                </h3>
                <div class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">storefront</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_disclosure_distance_public') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_disclosure_distance_public_desc') }}</p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">grid_on</span>
                        <div>
                            <div class="font-semibold text-on-surface text-sm">{{ __('pages.content_pledge_algo_disclosure_distance_private') }}</div>
                            <p class="text-on-surface-variant text-sm mt-1">{{ __('pages.content_pledge_algo_disclosure_distance_private_desc') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_disclosure_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_disclosure_design_2') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_disclosure_design_3') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Link --}}
            <div class="text-center">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/LocationDisclosureService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_disclosure') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 9. Trending & Popular ────────────────────────────────── --}}
    <section id="trending" class="py-16 sm:py-20 bg-surface-container-low scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">trending_up</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_trending') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_trending_explanation') }}
            </p>

            {{-- Selection Criteria --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">filter_list</span>
                    {{ __('pages.content_pledge_algo_trending_criteria') }}
                </h3>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_trending_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_trending_table_parameter') }}</th>
                            <th class="text-left py-2 font-medium">{{ __('pages.content_pledge_algo_trending_table_value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_trending_geo_scope') }}</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_trending_geo_value') }} (~19.5km &times; 39km)</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_trending_time_window') }}</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_trending_time_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('common.content_visibility') }}</td>
                            <td class="py-2">{{ __('pages.content_pledge_algo_trending_visibility_value') }}</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_trending_sort') }}</td>
                            <td class="py-2 font-mono">participants DESC, created_at DESC</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_trending_limit') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_trending_top_per_tile') }}</td>
                        </tr>
                        <tr>
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_trending_cache_ttl') }}</td>
                            <td class="py-2 font-mono">{{ __('pages.content_pledge_algo_cache_ttl_value') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_trending_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_trending_design_2') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Links --}}
            <div class="text-center flex flex-wrap justify-center gap-3">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/DashboardCacheService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_dashboard_cache') }}
                </a>
                <a href="https://github.com/roundup-games/platform/blob/main/app/Jobs/WarmTrendingNearby.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_warm_trending') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── 10. Platform Score ─────────────────────────────────── --}}
    <section id="platform-score" class="py-16 sm:py-20 bg-surface scroll-mt-24">
        <div class="max-w-4xl mx-auto px-4 sm:px-6">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-12 h-12 bg-primary/10 rounded-full flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-primary text-2xl" aria-hidden="true">insights</span>
                </div>
                <h2 class="text-2xl sm:text-3xl font-heading font-bold tracking-tight text-on-surface">
                    {{ __('pages.heading_pledge_algo_platform') }}
                </h2>
            </div>

            <p class="text-on-surface-variant leading-relaxed mb-8">
                {{ __('pages.content_pledge_algo_platform_explanation') }}
            </p>

            {{-- Formula Block --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">function</span>
                    {{ __('pages.content_how_it_works') }}
                </h3>
                <div class="font-mono text-sm text-on-surface-variant bg-surface-container-lowest rounded-lg p-4 overflow-x-auto mb-4">
                    <p class="mb-2">score = (favorites &times; w&#8321;) + (games &times; w&#8322;)</p>
                    <p>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;+ (campaigns &times; w&#8323;) + (active_games &times; w&#8324;)</p>
                </div>
                <table class="w-full text-sm text-on-surface-variant">
                    <caption class="sr-only">{{ __('pages.content_pledge_algo_platform_caption') }}</caption>
                    <thead>
                        <tr class="border-b border-outline-variant">
                            <th class="text-left py-2 pr-4 font-medium">{{ __('pages.content_pledge_algo_table_signal') }}</th>
                            <th class="text-center py-2 pr-4 font-medium">{{ __('games.action_type_boardgame') }}</th>
                            <th class="text-center py-2 font-medium">{{ __('pages.content_pledge_algo_table_ttrpgs') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_signal_favorites') }}</td>
                            <td class="py-2 pr-4 text-center font-mono">10</td>
                            <td class="py-2 text-center font-mono">10</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('gws.label_total_games') }}</td>
                            <td class="py-2 pr-4 text-center font-mono">3</td>
                            <td class="py-2 text-center font-mono">3</td>
                        </tr>
                        <tr class="border-b border-outline-variant/50">
                            <td class="py-2 pr-4">{{ __('campaigns.content_campaigns') }}</td>
                            <td class="py-2 pr-4 text-center font-mono">5</td>
                            <td class="py-2 text-center font-mono text-primary font-bold">15</td>
                        </tr>
                        <tr>
                            <td class="py-2 pr-4">{{ __('pages.content_pledge_algo_signal_active_games') }}</td>
                            <td class="py-2 pr-4 text-center font-mono text-primary font-bold">20</td>
                            <td class="py-2 text-center font-mono">10</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {{-- Design Decisions --}}
            <div class="bg-surface-container-high rounded-xl p-6 mb-8 border border-outline-variant">
                <h3 class="font-heading font-semibold text-on-surface mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-lg" aria-hidden="true">lightbulb</span>
                    {{ __('pages.content_pledge_algo_design_heading') }}
                </h3>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_platform_design_1') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="material-symbols-outlined text-primary text-lg mt-0.5 shrink-0" aria-hidden="true">chevron_right</span>
                        <span class="text-on-surface-variant text-sm leading-relaxed">{{ __('pages.content_pledge_algo_platform_design_2') }}</span>
                    </li>
                </ul>
            </div>

            {{-- GitHub Link --}}
            <div class="text-center">
                <a href="https://github.com/roundup-games/platform/blob/main/app/Services/PlatformScoreService.php"
                   target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 px-5 py-2.5 bg-surface-container-lowest text-on-surface rounded-xl font-semibold hover:bg-surface-container-low transition-colors text-sm shadow-ambient border border-outline-variant">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">open_in_new</span>
                    {{ __('pages.content_pledge_algo_source_platform') }}
                </a>
            </div>
        </div>
    </section>

    {{-- ── CTA ─────────────────────────────────────────────────── --}}
    <section class="py-16 sm:py-20 bg-primary text-on-primary">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 text-center">
            <h2 class="text-3xl sm:text-4xl font-heading font-bold tracking-tight">
                {{ __('pages.content_pledge_algo_cta_heading') }}
            </h2>
            <p class="mt-4 text-on-primary/80 max-w-xl mx-auto">
                {{ __('pages.content_pledge_algo_cta_body') }}
            </p>
            <div class="mt-8 flex flex-wrap justify-center gap-4">
                <a href="https://github.com/roundup-games/platform" target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center px-6 py-3 bg-surface text-primary rounded-xl font-semibold hover:bg-surface-container-lowest transition-colors text-sm shadow-md">
                    <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">code</span>
                    {{ __('pages.content_pledge_algo_cta_github') }}
                </a>
                @guest
                    <a href="{{ route('login') }}" wire:navigate
                       class="inline-flex items-center px-6 py-3 bg-on-primary/20 text-on-primary rounded-xl font-semibold hover:bg-on-primary/30 transition-colors text-sm border border-on-primary/30">
                        <span class="material-symbols-outlined mr-2 text-lg" aria-hidden="true">person_add</span>
                        {{ __('pages.content_pledge_algo_cta_join') }}
                    </a>
                @endguest
            </div>
        </div>
    </section>

    {{-- Content-stewardship temporal signal (GEO E-E-A-T) — date lives in config/content-reviews.php --}}
    <div class="max-w-3xl mx-auto px-4 pb-12">
        <x-content-review-note page="our-pledge/algorithms" />
    </div>
</x-public-layout>
