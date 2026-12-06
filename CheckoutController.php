<?php

namespace App\Http\Controllers\Stripe;

use App\Models\Donation;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

// Route::post('/donate', [CheckoutController::class, 'donate'])->name('donation.store');
// Route::post('/subscribe', [CheckoutController::class, 'subscribe'])->name('donation.subscribe');
class CheckoutController extends Controller
{
	/**
	 * Handle a one-time donation checkout redirect.
	 */
	public function donate(Request $request, StripeService $stripeService): Response
	{
		$validated = $request->validate([
			'name' => ['required', 'string', 'max:100'],
			'email' => ['required', 'email', 'max:255'],
			'amount' => ['required', 'numeric', 'min:5', 'max:500000'],
			'message' => ['nullable', 'string', 'max:255'],
			'currency' => ['sometimes', 'string', Rule::in(['PLN', 'EUR', 'USD', 'GBP'])],
		]);

		return $stripeService->redirectToOneTimeDonation($request, $validated);
	}

	/**
	 * Handle a recurring donation subscription checkout redirect.
	 */
	public function subscribe(Request $request, StripeService $stripeService): Response
	{
		$validated = $request->validate([
			'name' => ['required', 'string', 'max:100'],
			'amount' => ['required', 'numeric', 'min:5', 'max:500000'],
			'email' => ['required', 'email', 'max:255'],
			'message' => ['nullable', 'string', 'max:255'],
			'interval' => ['sometimes', 'string', Rule::in(['month', 'year'])],
			'currency' => ['sometimes', 'string', Rule::in(['PLN', 'EUR', 'USD', 'GBP'])],
		]);

		return $stripeService->redirectToRecurringDonation($request, $validated);
	}

	/**
	 * Request access to Stripe Customer Portal (direct for logged-in users, signed email link for guests).
	 *
	 * Route::post('/donate/portal', [CheckoutController::class, 'portal'])->name('donation.portal');
	 * Route::get('/donate/portal/{customer}', [CheckoutController::class, 'accessGuestPortal'])->middleware('signed')->name('donation.portal.access');
	 */
	public function portal(Request $request, StripeService $stripeService): Response
	{
		$user = $request->user();

		// Authenticated user email is verified, redirect immediately
		if ($user !== null) {
			$customerId = $user->stripe_id
				?? Donation::where('email', $user->email)
				->whereNotNull('stripe_customer_id')
				->latest()
				->value('stripe_customer_id');

			if (! $customerId) {
				return back()->withErrors(['portal' => 'No active subscription found.']);
			}

			return $stripeService->redirectToPortal($customerId, route('donation.form'));
		}

		// Guest validate email and send a temporary signed link instead of direct redirect
		$validated = $request->validate([
			'email' => ['required', 'email', 'max:255'],
		]);

		$email = strtolower(trim($validated['email']));

		$customerId = Donation::where('email', $email)
			->whereNotNull('stripe_customer_id')
			->latest()
			->value('stripe_customer_id');

		if ($customerId) {
			$signedUrl = URL::temporarySignedRoute(
				'donation.portal.access',
				now()->addMinutes(30),
				['customer' => $customerId]
			);

			// Send simple raw or Mailable notification with $signedUrl
			Mail::raw("Click the link below to manage your recurring donation:\n\n{$signedUrl}", function ($message) use ($email) {
				$message->to($email)->subject('Manage your recurring donation');
			});
		}

		return back()->with('status', 'If a subscription exists for this email, we have sent a management link.');
	}

	/**
	 * Verify temporary signed URL from guest's email and redirect to Stripe Billing Portal.
	 */
	public function accessGuestPortal(Request $request, string $customer, StripeService $stripeService): Response
	{
		if (! $request->hasValidSignature()) {
			abort(403, 'Invalid or expired link.');
		}

		return $stripeService->redirectToPortal($customer, route('donation.form'));
	}
}
