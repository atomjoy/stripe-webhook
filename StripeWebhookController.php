<?php

namespace App\Http\Controllers\Stripe;

use App\Events\Donations\DonationReceived;
use App\Models\Donation;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\UniqueConstraintViolationException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeObject;
use Stripe\Webhook;
use Throwable;
use UnexpectedValueException;

// Donations with subscriptions
class StripeWebhookController extends Controller
{
	public function __invoke(Request $request): Response
	{
		$payload = $request->getContent();
		$sigHeader = $request->header('Stripe-Signature');
		$webhookSecret = config('donations.stripe.webhook_secret');

		try {
			$event = Webhook::constructEvent($payload, (string) $sigHeader, (string) $webhookSecret);
		} catch (UnexpectedValueException $e) {
			Log::warning('[StripeWebhook] Invalid payload.', ['error' => $e->getMessage()]);
			return response('Invalid payload', 400);
		} catch (SignatureVerificationException $e) {
			Log::warning('[StripeWebhook] Invalid signature.', ['error' => $e->getMessage()]);
			return response('Invalid signature', 400);
		}

		switch ($event->type) {
			// User completed the Stripe Checkout flow (one-time & initial subscription)
			case 'checkout.session.completed':
				$session = $event->data->object;

				// Pomijasz subscription (będzie rozliczona poniżej)
				if ($session->mode === 'subscription') {
					break;
				}

				// Jeśli płatność przeszła od razu (np. BLIK, Karta, Przelewy24).
				// Dla manual_capture też jest paid choć środki są tylko zablokowane
				// i trzeba je przyjąć lub odrzucić przez StripApi!
				if ($session->payment_status === 'paid') {
					$this->fulfillDonation($session);
				} else {
					// Status unpaid: Czeka na fizyczne zaksięgowanie środków (kredyt)
					// Status no_payment_required Dla płatności z kwotą 0 (triale)
					Log::info("[StripeWebhook] Async payment initiated: {$session->id}");
				}
				break;

			// Bank potwierdził przelew dla statusu Unpaid
			case 'checkout.session.async_payment_succeeded':
				$session = $event->data->object;
				$this->fulfillDonation($session);
				break;

			// Bank odrzucił przelew (nie ma znaczenia)
			case 'checkout.session.async_payment_failed':
				$session = $event->data->object;
				$this->markDonationAsFailed($session->id);
				Log::warning("[StripeWebhook] Async payment failed: {$session->id}");
				break;

			// Sesja checkout wygasła klient zrezygnował (nie ma znaczenia)
			case 'checkout.session.expired':
				$session = $event->data->object;
				$this->markDonationAsFailed($session->id);
				Log::info("[StripeWebhook] Checkout session expired: {$session->id}");
				break;

			// Cykliczne odnawianie subskrypcji (bramka stripe przetworzyła płatność)
			case 'invoice.payment_succeeded':
				$invoice = $event->data->object;
				// Bardziej elastyczna jest invoice.paid potwierdzenia z panelu lub faktura zerowa (Mark as paid / Out-of-band)
				break;

			// Cykliczne odnawianie subskrypcji miesięczne lub roczne (faktura zerowa lub zatwierdzeniw faktury z panelu)
			case 'invoice.paid':
				$invoice = $event->data->object;
				$subscriptionId = $invoice->subscription
					?? $invoice->parent->subscription_details->subscription
					?? null; // Potrzebne do testów z cli

				if (! empty($subscriptionId)) {
					$this->fulfillRecurringDonation($invoice);
				}
				break;

			// Błąd odnowienia płatności (nie ma znaczenia)
			case 'invoice.payment_failed':
				$invoice = $event->data->object;
				if (! empty($invoice->subscription)) {
					Log::warning("[StripeWebhook] Recurring renewal failed: {$invoice->subscription}");
				}
				break;

			// Utworzenie subskrypcji (nie ma znaczenia)
			case 'customer.subscription.created':
				$subscription = $event->data->object;
				Log::info("[StripeWebhook] Subscription created: {$subscription->id} (Customer: {$subscription->customer})");
				break;

			// Rezygnacja z subskrypcji (nie ma znaczenia)
			case 'customer.subscription.deleted':
				$subscription = $event->data->object;
				Log::info("[StripeWebhook] Subscription deleted: {$subscription->id} (Customer: {$subscription->customer})");
				break;

			// Tu jeszcze możesz zwrócić sporną kwotę z transakcji kartą (tylko karty)
			case 'radar.early_fraud_warning.created':
				$warning = $event->data->object;
				if ($warning->actionable) {
					$this->processFraudWarning($warning);
				}
				break;

			// Tu już jest za poóźno i 90PLN bezzwrotnie zostało zabrane z konta a kwota sporna zablokowana w Stripe (tylko karty)
			case 'charge.dispute.created':
				$dispute = $event->data->object;
				$this->handleDisputeCreated($dispute);
				break;

			default:
				Log::info('[StripeWebhook] Nieobsługiwane zdarzenie ' . $event->type);
		}

		return response('Webhook handled', 200);
	}

	/**
	 * Save or confirm the initial donation record (one-time or first subscription payment).
	 */
	protected function fulfillDonation(StripeObject $session): void
	{
		$email = $session->customer_details->email ?? $session->customer_email;

		try {
			$donation = Donation::withTrashed()->firstOrCreate(
				['stripe_session_id' => $session->id],
				[
					'user_id' => ($session->metadata->user_id ?? null) ?: null,
					'stripe_payment_id' => $session->payment_intent,
					'stripe_invoice_id' => $session->invoice,
					'stripe_customer_id' => $session->customer,
					'stripe_billing_reason' => $session->mode === 'subscription' ? 'subscription_create' : null,
					'name' => $session->metadata->name ?? 'Anonim',
					'email' => $email,
					'message' => ($session->metadata->message ?? null) ?: null,
					'ip' => ($session->metadata->ip ?? null) ?: null,
					'amount' => bcdiv((string) $session->amount_total, '100', 2),
					'currency' => strtoupper($session->currency),
					'status' => 'paid',
				]
			);

			// Trigger event only when created
			if ($donation->wasRecentlyCreated) {
				DonationReceived::safeDispatch($donation);
			}
		} catch (UniqueConstraintViolationException) {
			// Duplicate checkout session webhook caught by DB unique index safe to ignore
		}
	}

	/**
	 * Create a new donation record for subsequent recurring subscription cycles.
	 */
	protected function fulfillRecurringDonation(StripeObject $invoice): void
	{
		// Initial invoice was already saved by checkout.session.completed above (delete it)
		// if ($invoice->billing_reason === 'subscription_create') { return; }

		$metadata = $invoice->parent->subscription_details->metadata
			?? $invoice->subscription_details->metadata
			?? null;

		$email = $invoice->customer_email
			?? ($metadata->email ?? null)
			?? 'brak-email@stripe.local';

		try {
			$donation = Donation::withTrashed()->firstOrCreate(
				['stripe_invoice_id' => $invoice->id],
				[
					'user_id' => ($metadata->user_id ?? null) ?: null,
					'stripe_customer_id' => $invoice->customer,
					'stripe_billing_reason' => $invoice->billing_reason,
					'name' => ($metadata->name ?? null) ?: __('Patron'),
					'email' => $email,
					'message' => ($metadata->message ?? null) ?: __('Patron subscription'),
					'ip' => ($metadata->ip ?? null) ?: null,
					'amount' => bcdiv((string) $invoice->amount_paid, '100', 2),
					'currency' => strtoupper($invoice->currency),
					'status' => 'paid',
				]
			);

			// Trigger event only when created
			if ($donation->wasRecentlyCreated) {
				DonationReceived::safeDispatch($donation);
			}
		} catch (UniqueConstraintViolationException) {
			// Duplicate invoice webhook caught by DB unique index safe to ignore
		}
	}

	/**
	 * Mark pending donation as failed when checkout expires or async payment fails.
	 */
	protected function markDonationAsFailed(string $sessionId): void
	{
		Donation::withTrashed()->where('stripe_session_id', $sessionId)
			->where('status', 'pending')->update(['status' => 'failed']);
	}

	/**
	 * Reakcja na ostrzeżenie o wymuszeniu
	 *
	 * @param Object $warning
	 * @return void
	 */
	protected function processFraudWarning($warning)
	{
		$stripe = new StripeClient(config('donations.stripe.secret'));

		try {
			// Sprawdza, czy może jeszcze zareagować (czy nie powstał już spór lub zwrot)
			if (!$warning->actionable) {
				Log::info("[StripeWebhookEFW] EFW {$warning->id} nie jest już actionable (spór prawdopodobnie już istnieje).");
				return;
			}

			// Natychmiastowy zwrot środków chroniący przed opłatą 90 PLN
			$stripe->refunds->create([
				'charge' => $warning->charge,
				'reason' => 'fraudulent',
			]);

			Log::info("[StripeWebhookEFW] EFW automatyczny zwrot wykonany dla charge: {$warning->charge}");
			Log::warning("[StripeWebhookEFW] EFW Info", [
				'efw_id' => $warning->id,
				'charge_id' => $warning->charge,
				'fraud_type' => $warning->fraud_type,
			]);

			// Pobranie szczegółów transakcji, aby znaleźć ID zapisanej karty (PaymentMethod)
			$charge = $stripe->charges->retrieve($warning->charge);

			if (!empty($charge->customer)) {
				// Anuluje wszystkie aktywne subskrypcje tego oszusta,
				// żeby Stripe nie ponowił płatności za miesiąc
				$subscriptions = $stripe->subscriptions->all([
					'customer' => $charge->customer,
					'status' => 'active',
				]);

				foreach ($subscriptions->data as $subscription) {
					$stripe->subscriptions->cancel($subscription->id);
				}

				Log::info("[StripeWebhookEFW] Usuwanie subscrypcji {$charge->customer} powiązanych z EFW.");

				// Tutaj zablokuj konto użytkownika w Laravelu (jak posiadasz)
				// Np. znajdź użytkownika po $charge->customer i zablokuj mu dostęp
				// lub oznacz subskrypcję jako nieaktywną:
				// User::where('stripe_customer_id', $charge->customer)->update([
				//     'stripe_payment_method_id' => null,
				//     'subscription_active' => false,
				//     'is_banned' => true,
				// ]);
			}

			if (!empty($charge->payment_method)) {
				// Odpina skradzioną kartę od klienta w Stripe
				$stripe->paymentMethods->detach($charge->payment_method);
				Log::info("[StripeWebhookEFW] Odpięto kartę {$charge->payment_method} powiązaną z EFW.");
			}
		} catch (Throwable $e) {
			Log::error("[StripeWebhookEFW] Błąd podczas obsługi EFW dla charge {$warning->charge}: " . $e->getMessage());
		}
	}

	/**
	 * Reakcja na chargeback z banku opłata 90PLN pobrana tylko dla kart platniczych (bezzwrotna)
	 *
	 * @param mixed $dispute
	 * @return void
	 */
	protected function handleDisputeCreated(mixed $dispute): void
	{
		$chargeId = $dispute->charge;
		$amount = $dispute->amount / 100; // Kwota w pełnych jednostkach (np. PLN)
		$currency = strtoupper($dispute->currency);
		$reason = $dispute->reason;

		// Pobranie opłaty manipulacyjnej (np. 90 PLN) z balance_transactions
		$fee = 0;
		if (!empty($dispute->balance_transactions)) {
			$fee = $dispute->balance_transactions[0]->fee / 100;
		}

		Log::alert("[StripeWebhookChargeback] Nowy spór (Chargeback)!", [
			'dispute_id' => $dispute->id,
			'charge_id' => $chargeId,
			'kwota_sporu' => "{$amount} {$currency}",
			'oplata_manipulacyjna' => "{$fee} {$currency}",
			'powod' => $reason,
		]);

		// Tutaj event i blokuj klienta !!!
	}
}
