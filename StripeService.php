<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Stripe\Product;
use Stripe\StripeClient;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

// Donations with stripe
class StripeService
{
	protected StripeClient $stripe;

	public function __construct(?string $secret = null)
	{
		$secret = $secret ?? config('donations.stripe.secret');
		$this->stripe = new StripeClient($secret);
	}

	/**
	 * Get the user's Stripe Customer ID or create a new Stripe Customer and save it.
	 *
	 * @param User $user
	 * @return string Stripe Customer ID (cus_...)
	 * @throws ApiErrorException
	 */
	public function firstOrCreateCustomer(User $user): string
	{
		if (! empty($user->stripe_id)) {
			return $user->stripe_id;
		}

		$customer = $this->stripe->customers->create([
			'email' => $this->normalizeEmail($user->email),
			'name' => $user->name,
			'metadata' => [
				'user_id' => $user->id,
			],
		]);

		$user->forceFill([
			'stripe_id' => $customer->id,
		])->save();

		return $customer->id;
	}

	/**
	 * Create a new Stripe product with the slugified SKU stored in metadata.
	 *
	 * @param string $name
	 * @param string $sku
	 * @param string|null $description
	 * @param array<string, mixed> $extraMetadata
	 * @param string|null $imageUrl
	 * @return Product
	 * @throws ApiErrorException
	 */
	public function createProduct(
		string $name,
		string $sku,
		?string $description = null,
		array $extraMetadata = [],
		?string $imageUrl = null
	): Product {
		$params = [
			'name' => $name,
			'metadata' => array_merge($extraMetadata, [
				'sku' => Str::slug($sku),
			]),
		];

		$resolvedImage = $imageUrl
			?? config('donations.stripe.donate_image')
			?? url('/default/donate/donate.webp');

		if ($this->isPublicUrl($resolvedImage)) {
			$params['images'] = [$resolvedImage];
		}

		if ($description !== null) {
			$params['description'] = $description;
		}

		return $this->stripe->products->create($params);
	}

	/**
	 * Search for an active Stripe product by the 'sku' metadata key.
	 *
	 * @param string $sku
	 * @return Product|null
	 * @throws ApiErrorException
	 */
	public function findBySku(string $sku): ?Product
	{
		$slugSku = Str::slug($sku);

		$result = $this->stripe->products->search([
			'query' => "active:'true' AND metadata['sku']:'{$slugSku}'",
			'limit' => 1,
		]);

		return $result->data[0] ?? null;
	}

	/**
	 * Find a product by SKU or create a new one if it does not exist.
	 *
	 * @param string $name
	 * @param string $sku
	 * @param string|null $description
	 * @return Product
	 * @throws ApiErrorException
	 */
	public function firstOrCreateBySku(string $name, string $sku, ?string $description = null): Product
	{
		$existingProduct = $this->findBySku($sku);

		if ($existingProduct !== null) {
			return $existingProduct;
		}

		return $this->createProduct($name, $sku, $description);
	}

	// Create Payment
	public function redirectToOneTimeDonation(Request $request, array $validated): Response
	{
		try {
			$product = $this->firstOrCreateBySku(
				name: 'One-time Donation',
				sku: 'one-time-donation',
			);

			return $this->redirectToPayment(
				productId: $product->id,
				amountInCents: $this->toCents($validated['amount']),
				customerEmail: $validated['email'],
				successUrl: route('donation.success') . '?session_id={CHECKOUT_SESSION_ID}',
				cancelUrl: route('donation.cancel'),
				currency: $validated['currency'] ?? 'PLN',
				metadata: [
					'type' => 'one_time_donation',
					'user_id' => $request->user()?->id,
					'name' => $validated['name'],
					'email' => $validated['email'],
					'message' => $validated['message'] ?? '',
					'ip' => $request->ip(),
					'terms_accepted' => 'true',
					'donation_type' => 'voluntary'
				],
			);
		} catch (Throwable $e) {
			report($e);
			return back()->withInput()->with('error', 'Nie udało się zainicjować płatności. Spróbuj ponownie za chwilę.');
		}
	}

	// Create subscription
	public function redirectToRecurringDonation(Request $request, array $validated): Response
	{
		try {
			$product = $this->firstOrCreateBySku(
				name: 'Recurring Donation',
				sku: 'recurring-donation',
			);

			return $this->redirectToSubscribe(
				productId: $product->id,
				amountInCents: $this->toCents($validated['amount']),
				interval: $validated['interval'] ?? 'month',
				customerEmail: $validated['email'],
				successUrl: route('donation.success') . '?session_id={CHECKOUT_SESSION_ID}',
				cancelUrl: route('donation.cancel'),
				currency: $validated['currency'] ?? 'PLN',
				metadata: [
					'type' => 'recurring_donation',
					'user_id' => $request->user()?->id,
					'name' => $validated['name'],
					'email' => $validated['email'],
					'message' => $validated['message'] ?? '',
					'ip' => $request->ip(),
					'terms_accepted' => 'true',
					'donation_type' => 'voluntary'
				],
			);
		} catch (Throwable $e) {
			report($e);
			return back()->withInput()->with('error', 'Nie udało się zainicjować płatności. Spróbuj ponownie za chwilę.');
		}
	}

	/**
	 * Create a one-time Stripe Checkout session and force an external Inertia redirect.
	 *
	 * @param string $productId Stripe Product ID (prod_...)
	 * @param int $amountInCents Amount in smallest currency unit (e.g. 5000 = 50.00 PLN)
	 * @param string $customerEmail
	 * @param string $successUrl
	 * @param string $cancelUrl
	 * @param string $currency
	 * @param array<string, mixed> $metadata
	 * @return Response
	 * @throws ApiErrorException
	 */
	public function redirectToPayment(
		string $productId,
		int $amountInCents,
		string $customerEmail,
		string $successUrl,
		string $cancelUrl,
		string $currency = 'pln',
		array $metadata = []
	): Response {
		$session = $this->stripe->checkout->sessions->create([
			'mode' => 'payment',
			'customer_email' => $this->normalizeEmail($customerEmail),
			'line_items' => [[
				'price_data' => [
					'product' => $productId,
					'unit_amount' => $amountInCents,
					'currency' => $this->normalizeCurrency($currency),
				],
				'quantity' => 1,
			]],
			'metadata' => $metadata,
			'payment_intent_data' => [
				'metadata' => $metadata,
			],
			'success_url' => $successUrl,
			'cancel_url' => $cancelUrl,
			// Wynagaj: wymuszenie 3D Secure dla każdej karty wspierającej ten protokół (przeniesienie odpowiedzialności na bank)
			'payment_method_options' => [
				'card' => [
					'request_three_d_secure' => 'any',
				],
			],
			// // Opcjonalnie: wymuszenie podania pełnego adresu i kodu pocztowego (zasila regułę AVS w Radar Lite)
			// 'billing_address_collection' => 'required',
			// // Opcjonalnie: zbieranie numeru telefonu (dodatkowy punkt dla analizy ryzyka AI i dowód w razie sporu)
			// 'phone_number_collection' => [
			// 	'enabled' => true,
			// ],
			// Opcjonalnie: jeśli chcesz zezwolić tylko na płatności kartą
			// 'allowed_payment_method_types' => ['card'],
			// Opcjonalnie: uruchom blokowanie i odbieranie środków na karcie
			// 'payment_intent_data' => [
			//     'capture_method' => 'manual', // Tylko dla kart. Blokuje środki na karcie i wymaga potwierdzenia z panelu lub Api
			// ],
		]);

		return Inertia::location($session->url);
	}

	/**
	 * Create a recurring Stripe Checkout session and force an external Inertia redirect.
	 *
	 * @param string $productId Stripe Product ID (prod_...)
	 * @param int $amountInCents Recurring amount in smallest currency unit
	 * @param string $interval Billing frequency ('day', 'week', 'month', 'year')
	 * @param string $customerEmail
	 * @param string $successUrl
	 * @param string $cancelUrl
	 * @param string $currency
	 * @param array<string, mixed> $metadata
	 * @return Response
	 * @throws ApiErrorException
	 */
	public function redirectToSubscribe(
		string $productId,
		int $amountInCents,
		string $interval,
		string $customerEmail,
		string $successUrl,
		string $cancelUrl,
		string $currency = 'pln',
		array $metadata = []
	): Response {
		$session = $this->stripe->checkout->sessions->create([
			'mode' => 'subscription',
			'customer_email' => $this->normalizeEmail($customerEmail),
			'line_items' => [[
				'price_data' => [
					'product' => $productId,
					'unit_amount' => $amountInCents,
					'currency' => $this->normalizeCurrency($currency),
					'recurring' => [
						'interval' => $interval,
					],
				],
				'quantity' => 1,
			]],
			'metadata' => $metadata,
			'subscription_data' => [
				// 'trial_period_days' => 7,
				// 'description' => 'Plan Pro — Konto: ' . $user->email, // Widoczne na fakturze e-mail
				'metadata' => $metadata,
			],
			'success_url' => $successUrl,
			'cancel_url' => $cancelUrl,
			// Wynagaj: wymuszenie 3D Secure dla każdej karty wspierającej ten protokół (przeniesienie odpowiedzialności na bank)
			'payment_method_options' => [
				'card' => [
					'request_three_d_secure' => 'any',
				],
			],
		]);

		return Inertia::location($session->url);
	}

	/**
	 * Redirect customer to Stripe Billing Portal to manage or cancel subscriptions.
	 *
	 * @param string $customerId Stripe Customer ID (cus_...)
	 * @param string $returnUrl
	 * @return Response
	 * @throws ApiErrorException
	 */
	public function redirectToPortal(string $customerId, string $returnUrl): Response
	{
		$session = $this->stripe->billingPortal->sessions->create([
			'customer' => $customerId,
			'return_url' => $returnUrl,
		]);

		return Inertia::location($session->url);
	}

	/**
	 * Convert a decimal amount (e.g. "49.99" or "49,99") to integer cents using BCMath.
	 *
	 * @param string|int|float $amount
	 * @return int
	 */
	public static function toCents(string|int|float $amount): int
	{
		$normalized = str_replace(',', '.', trim((string) $amount));

		return (int) bcmul($normalized, '100', 0);
	}

	/**
	 * Convert a int amount to decimal.
	 *
	 * @param string|int $amount
	 * @return string
	 */
	public static function toDecimal(string|int $amount): string
	{
		return bcdiv((string) $amount, '100', 2);
	}

	/**
	 * Normalize email address.
	 *
	 * @param string $email
	 * @return string
	 */
	protected function normalizeEmail(string $email): string
	{
		return strtolower(trim($email));
	}

	/**
	 * Normalize currency code to lowercase trimmed ISO format required by Stripe.
	 *
	 * @param string $currency
	 * @return string
	 */
	protected function normalizeCurrency(string $currency): string
	{
		return strtolower(trim($currency));
	}

	// Check image url
	protected function isPublicUrl(string $url): bool
	{
		if (! filter_var($url, FILTER_VALIDATE_URL)) {
			return false;
		}

		$host = parse_url($url, PHP_URL_HOST);

		if (! $host || ! str_starts_with($url, 'https://')) {
			return false;
		}

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
		}

		return $host !== 'localhost'
			&& ! str_ends_with($host, '.test')
			&& ! str_ends_with($host, '.local');
	}
}
