<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\PhasedPaymentPlanMail;
use App\Mail\ProjectInProgressMail;
use App\Mail\ProjectLaunchedMail;
use App\Mail\ProjectQuoteReadyMail;
use App\Mail\SystemAlertMail;
use App\Models\ClientNotification;
use App\Models\Project;
use App\Models\SatisfactionSurvey;
use App\Models\User;
use App\Services\CarePlanActivator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class ProjectController extends Controller
{
    public function show(Project $project)
    {
        $project->load('user', 'milestones', 'uploads.user', 'uploads.replies', 'uploads.assignedDeveloper', 'uploads.attachments', 'payments', 'subscription', 'questionnaire', 'agreementSignature.template', 'carePlanAgreement.maintenancePlan', 'recommendations.submittedBy');

        return view('admin.projects.show', [
            'project' => $project,
            'uploadsByCategory' => $project->uploads->groupBy('category'),
            'developers' => User::developers(),
            'projectRequests' => $project->user->projectRequests()->latest()->get(),
        ]);
    }

    public function update(Request $request, Project $project)
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'required', 'in:onboarding,in_progress,review,launched,maintenance,canceled'],
            'status_message' => ['sometimes', 'nullable', 'string', 'max:255'],
            'preview_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'progress_override' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'total_price' => ['sometimes', 'nullable', 'numeric', 'min:1'],
            'discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'developer_id' => ['sometimes', 'nullable', 'exists:users,id'],
        ]);

        $settingPriceForFirstTime = array_key_exists('total_price', $validated)
            && $validated['total_price'] !== null
            && $project->total_price === null;

        $startingProgress = ($validated['status'] ?? null) === 'in_progress' && $project->status !== 'in_progress';
        $startingReview = ($validated['status'] ?? null) === 'review' && $project->status !== 'review';
        // "Mark Completed" in the admin UI — still stores 'launched' under the
        // hood (every other status check in the app already keys off that
        // value), just no longer set automatically. See Project::isEligibleForCompletion().
        $launching = ($validated['status'] ?? null) === 'launched' && $project->status !== 'launched';

        abort_if(
            $launching && ! $project->isEligibleForCompletion(),
            422,
            'This project cannot be marked Completed yet — the deposit, final payment, and client approval are all required first.'
        );

        if (array_key_exists('total_price', $validated)) {
            $validated['total_price'] = $validated['total_price'] !== null
                ? (int) round($validated['total_price'] * 100)
                : null;
        }

        if ($startingReview) {
            // A fresh review cycle — any prior approval no longer applies.
            $validated['review_started_at'] = now();
            $validated['client_approved_at'] = null;
        }

        $project->update($validated);

        if ($startingProgress) {
            dispatch(function () use ($project) {
                Mail::to($project->user->email)->send(new ProjectInProgressMail($project));
            })->afterResponse();
        }

        if ($launching) {
            SatisfactionSurvey::firstOrCreate(
                ['project_id' => $project->id],
                ['user_id' => $project->user_id],
            );

            // Care Plan billing only actually starts here — the payment
            // method was already saved (no charge) during onboarding via
            // Portal\CarePlanPaymentMethodController. Nothing to activate if
            // that step never ran (e.g. an older project, or the client
            // hasn't reached that step yet) or it's not still pending.
            $subscription = $project->subscription;

            if ($subscription && $subscription->isPending() && $subscription->stripe_payment_method_id) {
                (new CarePlanActivator)->activate(
                    $subscription,
                    $project->user->getOrCreateStripeCustomerId(),
                    $subscription->stripe_payment_method_id,
                );
            }

            dispatch(function () use ($project, $subscription) {
                Mail::to($project->user->email)->send(new ProjectLaunchedMail($project, $subscription));

                $teamRecipients = array_unique(array_filter([config('mail.support_address'), $project->developer?->email]));

                Mail::to($teamRecipients)->send(new SystemAlertMail(
                    'Project Completed — '.$project->name,
                    $project->hasNoCarePlanOnFile()
                        ? "{$project->user->name}'s project was marked Completed — paid in full and approved. NOTE: this client has no Care Plan on file (chose \"No Care Plan\" while it was briefly offered), so no recurring billing was started. Please follow up so they choose a plan."
                        : "{$project->user->name}'s project was marked Completed — paid in full, approved, and the Website Care Plan is now active.",
                    [
                        'Client' => $project->user->name,
                        'Project' => $project->name,
                    ],
                ));
            })->afterResponse();
        }

        // Quoting a price for the first time auto-creates the initial 50%
        // deposit request and emails the client — they're shown a "preparing
        // your quote" waiting state on their dashboard until this happens.
        if ($settingPriceForFirstTime && ! $project->depositPayment()) {
            $depositPayment = $project->payments()->create([
                'description' => 'Initial 50% Project Deposit',
                'kind' => 'deposit',
                'amount' => (int) round($project->discountedTotalPrice() / 2),
            ]);

            Mail::to($project->user->email)->send(new ProjectQuoteReadyMail($project, $depositPayment));

            ClientNotification::send(
                $project->user,
                'quote_ready',
                'Your project quote is ready',
                'Pay your initial 50% deposit to kick off development.',
                route('portal.payments.index'),
            );
        }

        return back()->with('status', 'Project updated.');
    }

    /**
     * One-off action for Unity Auto Group's (project #7) special phased
     * payment arrangement — sends the explanatory email covering the
     * 3-phase schedule and Care Plan timing. Hardcoded to this one project
     * rather than built as a general per-project "phases" feature, since
     * this is a special case, not the standard 50%-deposit flow every
     * other project uses.
     */
    public function sendPaymentInstructions(Project $project)
    {
        abort_unless($project->id === 7, 404);

        Mail::to($project->user->email)->send(new PhasedPaymentPlanMail($project, [
            [
                'label' => 'Phase 1: Landing Page',
                'description' => 'A polished, ready-to-launch landing page so you have something live and working right away.',
                'amount' => 60000,
            ],
            [
                'label' => 'Phase 2: Website Development',
                'description' => 'The full site build-out — every page, all your content, and the complete design brought to life.',
                'amount' => 80000,
            ],
            [
                'label' => 'Phase 3: Advanced Configuration & Automation',
                'description' => 'Integrations, automations, and final configuration to get everything running smoothly behind the scenes.',
                'amount' => 80000,
            ],
        ], 14900));

        return back()->with('status', 'Payment instructions emailed to '.$project->user->name.'.');
    }

    public function resetClientPassword(Project $project)
    {
        $project->user->update([
            'password' => Hash::make('admin123'),
        ]);

        return back()->with('status', "Password reset to \"admin123\" for {$project->user->name}.");
    }

    /**
     * Manual override for support cases — e.g. a client paid by some method
     * Stripe never sees, or the automated grace-period check needs overriding.
     * The normal path is fully automatic (StripeWebhookController restores
     * access the moment Stripe confirms the subscription is active again).
     */
    public function restoreAccess(Project $project)
    {
        abort_unless($project->isSuspended(), 422, 'This project is not suspended.');

        $project->update(['suspended_at' => null]);

        return back()->with('status', 'Access restored for '.$project->user->name.'.');
    }
}
