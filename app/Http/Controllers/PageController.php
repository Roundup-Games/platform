<?php

namespace App\Http\Controllers;

use App\Dto\ContactFormSubmission;
use App\Enums\ContactFormVerdict;
use App\Enums\SafetyTool;
use App\Enums\SafetyToolCategory;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\User;
use App\SEO\AlgorithmsSchema;
use App\SEO\FaqPageSchema;
use App\SEO\OrganizationSchema;
use App\Services\Cloudflare\TurnstileClient;
use App\Services\ContactFormGate;
use Escalated\Laravel\Models\Department;
use Escalated\Laravel\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RalphJSmit\Laravel\SEO\SchemaCollection;
use RalphJSmit\Laravel\SEO\Support\SEOData;

class PageController extends Controller
{
    /** @return View */
    public function home()
    {
        // Weekly rolling activity stats, cached: three aggregates (one over a
        // games⋈participants join) ran per request on the hottest anonymous
        // page, and marketing copy tolerates minutes of staleness. The 10-min
        // TTL keeps "this week" boundaries effectively live.
        [$sessionsThisWeek, $activeCampaigns, $peopleThisWeek] = Cache::remember(
            'home:stats:v1',
            now()->addMinutes(10),
            function (): array {
                // Weekly rolling activity: sessions happening this week.
                // Wall-calendar bucket pinned to Europe/Berlin (R089); the
                // boundaries convert back to UTC instants for the column —
                // one community-clock reading for both bounds so a request
                // straddling midnight cannot mix two different "now"s.
                $communityNow = community_now();
                $startOfWeek = $communityNow->copy()->startOfWeek()->utc();
                $endOfWeek = $communityNow->copy()->endOfWeek()->utc();

                $sessionsThisWeek = Game::query()
                    ->public()
                    ->where('date_time', '>=', $startOfWeek)
                    ->where('date_time', '<=', $endOfWeek)
                    ->count();

                // Active campaigns (non-completed, public)
                $activeCampaigns = Campaign::query()
                    ->where('visibility', 'public')
                    ->where('status', '!=', 'completed')
                    ->count();

                // Total participants across this week's public scheduled sessions
                $peopleThisWeek = Game::query()
                    ->where('games.visibility', 'public')
                    ->where('games.status', 'scheduled')
                    ->where('games.date_time', '>=', $startOfWeek)
                    ->where('games.date_time', '<=', $endOfWeek)
                    ->join('game_participants', 'games.id', '=', 'game_participants.game_id')
                    ->count();

                return [$sessionsThisWeek, $activeCampaigns, $peopleThisWeek];
            }
        );

        $schema = SchemaCollection::initialize();
        $schema->markup[OrganizationSchema::class][] = fn (OrganizationSchema $s) => $s;

        seo(new SEOData(
            title: __('pages.seo_title_home'),
            description: __('pages.seo_description_home'),
            schema: $schema,
        ));

        return view('pages.home', compact('sessionsThisWeek', 'activeCampaigns', 'peopleThisWeek'));
    }

    /** @return View */
    public function about()
    {
        seo(new SEOData(
            title: __('pages.seo_title_about'),
            description: __('pages.seo_description_about', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
        ));

        return view('pages.about');
    }

    public function howItWorks(): View
    {
        seo(new SEOData(
            title: __('pages.seo_title_how_it_works'),
            description: __('pages.seo_description_how_it_works', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
        ));

        return view('pages.how-it-works');
    }

    public function forOrganizers(): View
    {
        // Cached EXISTS-subquery user count — same rationale as home():stats.
        $organizerCount = Cache::remember(
            'pages:organizer-count:v1',
            now()->addMinutes(30),
            fn () => User::has('ownedGames')->count(),
        );

        seo(new SEOData(
            title: __('pages.seo_title_for_organizers'),
            description: __('pages.seo_description_for_organizers'),
        ));

        return view('pages.for-organizers', compact('organizerCount'));
    }

    public function contact(): View
    {
        seo(new SEOData(
            title: __('pages.seo_title_contact'),
            description: __('pages.seo_description_contact', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
        ));

        $turnstile = app(TurnstileClient::class);

        return view('pages.contact', [
            'turnstileSiteKey' => $turnstile->isEnabled() ? $turnstile->siteKey() : null,
        ]);
    }

    public function faq(): View
    {
        $schema = SchemaCollection::initialize();
        $schema->markup[FaqPageSchema::class][] = fn (FaqPageSchema $s) => $s;

        seo(new SEOData(
            title: __('faq.seo_title_faq'),
            description: __('faq.seo_description_faq', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
            schema: $schema,
        ));

        return view('pages.faq');
    }

    public function ourPledge(): View
    {
        seo(new SEOData(
            title: __('pages.seo_title_our_pledge'),
            description: __('pages.seo_description_our_pledge', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
        ));

        return view('pages.pledge');
    }

    public function algorithms(): View
    {
        $schema = SchemaCollection::initialize();
        $schema->markup[AlgorithmsSchema::class][] = fn (AlgorithmsSchema $s) => $s;

        seo(new SEOData(
            title: __('pages.seo_title_pledge_algorithms'),
            description: __('pages.seo_description_pledge_algorithms'),
            schema: $schema,
        ));

        return view('pages.pledge-algorithms');
    }

    public function roadAhead(): View
    {
        seo(new SEOData(
            title: __('roadmap.seo_title_road_ahead'),
            description: __('roadmap.seo_description_road_ahead', ['brand' => is_string($b = config('company.display_name')) ? $b : '']),
        ));

        return view('pages.road-ahead');
    }

    public function safetyTools(): View
    {
        $tools = SafetyTool::cases();
        $categories = SafetyToolCategory::cases();

        seo(new SEOData(
            title: __('safety.seo_title_safety_tools'),
            description: __('safety.seo_description_safety_tools'),
        ));

        return view('pages.safety-tools', compact('tools', 'categories'));
    }

    public function codeOfConduct(): View
    {
        seo(new SEOData(
            title: __('safety.seo_title_code_of_conduct'),
            description: __('safety.seo_description_code_of_conduct'),
        ));

        return view('pages.code-of-conduct');
    }

    public function privacy(): View
    {
        seo(new SEOData(
            title: __('common.nav_privacy'),
            description: __('privacy.seo_description'),
        ));

        return view('pages.privacy');
    }

    public function terms(): View
    {
        seo(new SEOData(
            title: __('common.nav_terms'),
            description: __('terms.seo_description'),
        ));

        return view('pages.terms');
    }

    public function impressum(): View
    {
        seo(new SEOData(
            title: __('impressum.heading_title'),
            description: __('impressum.seo_description'),
        ));

        return view('pages.impressum');
    }

    public function submitContact(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'in:general,account_recovery'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $gate = app(ContactFormGate::class);
        $submission = $this->contactFormSubmission($request, $validated['email']);
        $verdict = $gate->screen($submission);

        if ($verdict !== ContactFormVerdict::Accepted) {
            return $this->refuseContactSubmission($verdict);
        }

        $category = $validated['category'] ?? 'general';
        $isAccountRecovery = $category === 'account_recovery';

        // Account recovery → Account Support department; general → Contact department
        $departmentName = $isAccountRecovery ? 'Account Support' : 'Contact';
        $department = Department::where('name', $departmentName)->first();
        if ($department === null) {
            return redirect()
                ->route('contact')
                ->withErrors(['message' => __('support.error_unavailable')]);
        }

        $baseTicketData = [
            'subject' => $validated['subject'] ?? ($isAccountRecovery ? 'Account Recovery Request' : 'General Inquiry'),
            'description' => $validated['message'],
            'priority' => 'medium',
            'department_id' => $department->id,
            'metadata' => $submission->metadata(),
        ];
        if ($isAccountRecovery) {
            $baseTicketData['ticket_type'] = 'account_recovery';
        }

        if (auth()->check()) {
            /** @var User $user */
            $user = authenticatedUser();
            $user->escalatedTickets()->create($baseTicketData);
        } else {
            Ticket::create($baseTicketData + [
                'guest_name' => $validated['name'],
                'guest_email' => $validated['email'],
                'guest_token' => Str::uuid()->toString(),
            ]);
        }

        $gate->recordAcceptance($submission->email);

        return redirect()->route('contact')->with('success', __('common.content_thank_you_for_your_message'));
    }

    /**
     * Answer a submission the gate refused. The honeypot and time-trap
     * verdicts are answered like an accepted one on purpose, so a script
     * cannot tell which defence it tripped — see
     * {@see ContactFormVerdict::isAnsweredLikeSuccess()}.
     */
    private function refuseContactSubmission(ContactFormVerdict $verdict): RedirectResponse
    {
        if ($verdict->isAnsweredLikeSuccess()) {
            return redirect()->route('contact')->with('success', __('common.content_thank_you_for_your_message'));
        }

        throw ValidationException::withMessages([
            'form' => __($verdict->refusalMessageKey()),
        ]);
    }

    /**
     * The validated request as the gate reads it.
     */
    private function contactFormSubmission(Request $request, string $email): ContactFormSubmission
    {
        $turnstileToken = $request->input('cf-turnstile-response');

        return new ContactFormSubmission(
            email: $email,
            honeypotFilled: filled($request->input('website')),
            formLoadedAt: $this->formLoadedAt($request),
            turnstileToken: is_scalar($turnstileToken) ? (string) $turnstileToken : null,
            clientIp: $request->ip(),
            userAgent: $request->userAgent(),
        );
    }

    /**
     * When the form was rendered, as epoch seconds, or null when the request
     * does not carry a plausible timestamp.
     */
    private function formLoadedAt(Request $request): ?int
    {
        $submittedAt = $request->input('form_loaded_at');

        if (! is_scalar($submittedAt) || ! ctype_digit((string) $submittedAt)) {
            return null;
        }

        $loadedAt = (int) $submittedAt;

        return $loadedAt > 0 ? $loadedAt : null;
    }
}
