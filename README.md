# Płatności Stripe - Webhook

Przy zwrocie środków Stripe zostawia sobie prowizję od płatności. Jeżeli płatność wykonana była kartą
klient może wystąpić o zwrot środków w banku (chargeback) i wtedy Stripe nalicza **90PLN** bezzwrotnej opłaty za spór.
Jak chcesz walczyć dopłacasz następne **90PLN**. Jak przegrasz tracisz **180PLN** jak wygrasz tylko **90PLN**.
Tak czy siak jesteś w dupie bo kilka zwrotów z kart może zabić zysk. Jeżeli świadczysz usługi 
nisko marżowe to Stripe też nie jest dla Ciebie, w przypadku zwrotu tracisz prowizję 
i przy zwrotach tracisz **3-4%** od kwoty transakcji nie licząc opłat za wysyłkę/kuriera w 2 strony 
czy ewentualnych chargebacków dla płatności kartami. W niektórych branżach **zwroty to 40%** tego co wysłane do klienta.
Można **zablokować płatności kartą** i zostawić tylko **BLIK, PRZELEWY24 i BLIK cykliczny**! 
Znacznie taniej może być skorzystać z dostawców płatności lokalnych z danego kraju Stripe to dobre rozwiązanie 
dla donate i subskrypcji na dobra wirtualne bez kosztów wytworzenia/zakupu.

## Jak zabezpieczyć się przed utratą pieniędzy na starcie

* **Wymuś 3D Secure (3DS).** Włącz w panelu Stripe Radar regułę wymuszającą autoryzację 3D Secure dla każdej płatności (szczególnie kartami spoza Polski lub przy pierwszym zakupie). Gdy klient potwierdzi płatność w aplikacji bankowej, odpowiedzialność za oszustwo (tzw. *liability shift*) przechodzi na bank, a Ty jesteś chroniony przed chargebackami typu *fraudulent*.
* **Automatyczny zwrot przy EFW.** Wykorzystaj webhook `radar.early_fraud_warning.created`, o którym mowa poniżej. Jeśli płatność opiewa na małą kwotę (np. poniżej 100–150 PLN), opłaca się zrobić automatyczny zwrot przez API w chwili otrzymania ostrzeżenia – tracisz wtedy tylko wartość zamówienia, ale unikasz kary 90 PLN za spór.
* **Prosta polityka zwrotów i widoczny kontakt.** Większość sporów nie wynika z kradzieży kart, ale z tego, że klient zapomniał o subskrypcji albo nie mógł znaleźć przycisku „Anuluj”. Umieść swój adres e-mail w opisie transakcji na wyciągu bankowym (`statement_descriptor`), żeby niezadowolony klient napisał do Ciebie, zamiast dzwonić do banku.
* **Zablokuj podejrzane kraje i karty przedpłacone.** Na samym początku działalności możesz w Stripe Radar ustawić darmowe reguły blokujące karty przedpłacone (`prepaid`) lub płatności z regionów, w których w ogóle nie sprzedajesz swoich usług.
* **Domyślna nazwa firmy (`Statement descriptor`).** Jest ustawiona globalnie w panelu Stripe (*Ustawienia -> Szczegóły publiczne*) i pojawia się przy każdej transakcji (np. `MOJAFIRMA.XX`).
* **Dynamiczny dopisek (`statement_descriptor_suffix`).** Przy płatnościach kartą pozwala połączyć skróconą nazwę firmy z nazwą planu (np. `MOJAFIRMA* PLAN PRO`). W Checkout Session przekazuje się go w parametrze `payment_intent_data` (dla płatności jednorazowych) lub konfiguruje na poziomie produktu/faktury dla subskrypcji.
* **Opis subskrypcji (`subscription_data.description`).** Dodatkowy tekst, który możesz przekazać w API podczas tworzenia sesji Checkout — pojawia się on jako notatka/opis na fakturze. Dodaj tam e-mail lub numer telefonu klienta:

```php
'subscription_data' => [
	'description' => 'Plan Pro — Konto: ' . \$user->email, // Widoczne na fakturze e-mail
	'metadata' => [
		'user_id' => \$user->id,
		// Potwierdzenia regulaminu, adres IP klienta itd.
	],
],
```

* **W panelu Stripe (Radar Lite) włącz zabezpieczenia.** Wejdź w *Radar -> Reguły (Rules)* i przełącz `Request 3D Secure if 3D Secure is supported for card` na aktywne. To zadziała od razu dla wszystkich płatności.
* **Dorzuć do swojego `sessions->create()` wymuszenie 3DS oraz opcjonalne filtry:**

```php
// Wymagaj: wymuszenie 3D Secure dla każdej karty wspierającej ten protokół (przeniesienie odpowiedzialności na bank)
'payment_method_options' => [
	'card' => [
		'request_three_d_secure' => 'any',
	],
],	
// Opcjonalnie: wymuszenie podania pełnego adresu i kodu pocztowego (zasila regułę AVS w Radar Lite)
'billing_address_collection' => 'required',
// Opcjonalnie: zbieranie numeru telefonu (dodatkowy punkt dla analizy ryzyka AI i dowód w razie sporu)
'phone_number_collection' => [
	'enabled' => true,
],
// Opcjonalnie: jeśli chcesz zezwolić tylko na płatności kartą
'allowed_payment_method_types' => ['card'],
// Opcjonalnie: tak zwane manual capture środków na karcie
'payment_intent_data' => [
	'capture_method' => 'manual', // Tylko dla kart. Blokuje środki na karcie i wymaga potwierdzenia z panelu lub API
],
```


## Najważniejsze dev

W Stripe tworzysz produkty (Product) na początku w panelu lub przez Api a dopiero wtedy dodajesz do nich Cenę (Price).
Ceny podaje się przy tworzeniu session checkout (z id produktu), nie tworzysz produktu dynamicznie bo będzie śmietnik 
w produktach w panelu Stripe. Wtedy bałagan będzie tylko w środku produktu z cenami.
Do cen możesz dodać lookup_key który może być sku wariantu a wtedy możesz wyszukiwać ceny po lookup_key. Zmiana lookup_key w panelu. 
Gdy w panelu Stripe przypiszesz istniejący lookup_key do nowej ceny (zaznaczając opcję przeniesienia klucza ze starej ceny), 
Stripe wyśle price.updated dla nowej ceny z ustawionym lookup_key na webhook. Przy anulowaniu subskrypcji wysyłasz do klienta tylko utworzony link
do swojej strony do anulowania subskrypcji. Nie wyszukuj nigdy Customer w Stripe po email dla nie potwierdzonych adresów email z formularza do session chcekout.

```php
$session = $this->stripe->checkout->sessions->create([
	'mode' => 'payment',
	'customer_email' => strtolower($customerEmail),
	'line_items' => [[
		'price_data' => [
			'product' => $productId, // Tu id produktu ze Stripe
			'unit_amount' => $amountInCents,
			'currency' => strtolower($currency),
		],
		'quantity' => 1,
	]],
	'metadata' => $metadata,
	'payment_intent_data' => [
		// 'statement_descriptor_suffix' => 'ZAM 123', // Id zamówienia po danych z statement_descriptor z panelu Stripe
		'metadata' => $metadata,
	],
	'success_url' => route('donation.success') . '?session_id={CHECKOUT_SESSION_ID}',
	'cancel_url' => route('donation.cancel'),
]);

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
		// 'description' => 'Plan Pro — Konto: ' . $user->email, // Widoczne na fakturze e-mail
		'metadata' => $metadata,
	],
	'success_url' => route('donation.success') . '?session_id={CHECKOUT_SESSION_ID}',
	'cancel_url' => route('donation.cancel'),
]);

# Price z lookup_key 
$lookupKey = 'pro_monthly';

$stripe = new StripeClient(config('services.stripe.secret'));

$prices = $stripe->prices->all([
	'lookup_keys' => [$lookupKey],
	'active' => true,
	'limit' => 1,
]);

if($prices->data[0]->id) {
	$session = $stripe->checkout->sessions->create([
	    'mode' => 'subscription',
	    'line_items' => [[
	        'price' => $prices->data[0]->id,
	        'quantity' => 1,
	    ]],
	    'success_url' => route('checkout.success') . '?session_id={CHECKOUT_SESSION_ID}',
	    'cancel_url' => route('checkout.cancel'),
	]);
}
```

## Webhooks

Dodaj webhook: **`https://example.com/webhooks/stripe`** i eventy w panelu. 
Przełącz na sandbox w pasku wyszukiwania na górze: **Stripe Api** i potem 
**Developer** do przejścia na webhooks panel. Jak wiesz jak to działa to 
potrzebujesz 4-5 webhooków do obsługi płatności.

```php
$events = [
  'payment_intent.payment_failed',
  'payment_intent.succeeded',
  'payment_intent.canceled',
  'payment_intent.requires_action',
  'checkout.session.completed',
  'checkout.session.async_payment_succeeded',
  'checkout.session.expired',
  'checkout.session.async_payment_failed',
  'charge.refunded',
  'charge.dispute.created',
  'customer.subscription.created',
  'customer.subscription.deleted',
  'customer.subscription.updated',
];

// !!! EFW (early fraud warning) dodaj koniecznie jak masz obsługę kart płatniczych (opłata za chargeback z banku na kartę 90PLN bezzwrotna) !!!
// !!! Lepiej dokonać zwrotu jak nic nie sprzedajesz materialnego (trzeba sprawdzić czy nie ma już cheargback) !!!
// !! Rozwiązanie blokada płatności kartami, zostawiasz tylko BLIK, PRZELEWY24 i BLIK cykliczny jak posiadasz !!!
radar.early_fraud_warning.created

// Charge dispute 90PLN w minus i blokada spornej kwoty tylko dla kart płatniczych (oplata bezzwrotna) !!!
// Stado baranów może wywołać lawinę strat na opłatach !!!
charge.dispute.created

// Refunds
charge.refunded

// Donations with Subscriptions
'invoice.paid',
'payment_intent.succeeded',
'payment_intent.payment_failed',
'payment_intent.amount_capturable_updated', // Opcja potrzebna tylko przy włączonym manual_capture dla kart

// Checkout
checkout.session.async_payment_failed
checkout.session.async_payment_succeeded
checkout.session.completed
checkout.session.expired

// Subscription
invoice.paid
invoice.payment_failed
invoice.payment_succeeded
payment_intent.created
payment_intent.succeeded
customer.subscription.created
customer.subscription.deleted
```

## Pobierz klucz i secrety

Zapisz wszystko w pliku .env na samym końcu. Klucze sandbox w Stripe mają słowo **_test_** i wtedy wiadomo że to sandbox!

```sh
# Stripe
STRIPE_MANUAL_CAPTURE=false
STRIPE_KEY=pk_test_...
STRIPE_SECRET=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
```

## Plik z konfiguracją

config/shop.php

```php
<?php

return [
	// Waluta
	'currency' => 'PLN',

	// Minimalna wartość zamówienia w groszach (40,00 zł)
	'min_order_total' => (int) env('SHOP_MIN_ORDER_TOTAL', 4000),

	// Koszt dostawy 20 PLN
	'min_shipping_cost' => env('SHOP_MIN_SHIPPING_COST', 2000),

	// Bezpłatna dostawa od kwoty 100 PLN
	'free_shipping_threshold' => env('SHOP_FREE_SHIPPING_THRESHOLD', 10000),

	// Płatności
	'stripe' => [
		'lang' => 'pl',
		'currency' => 'PLN',
		'key' => env('STRIPE_KEY'),
		'secret' => env('STRIPE_SECRET'),
		'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
		'manual_capture' => env('STRIPE_MANUAL_CAPTURE', false), // Potwierdzanie płatności dla kart
	],

	// Kurier
	'inpost' => [
		'sandbox'         => env('INPOST_SANDBOX', true), // true dla testów, false na produkcję
		'token'           => env('INPOST_SHIPX_TOKEN'),
		'organization_id' => env('INPOST_ORGANIZATION_ID'),
		'geowidget_token' => env('INPOST_GEOWIDGET_TOKEN'),
	],

	// Dane do faktury proforma
	'invoice_seller'  => [
		'name'    => 'Twoja Firma Sp. z o.o.',
		'address' => 'ul. Przykładowa 12, 00-001 Warszawa',
		'nip'     => '123-456-78-90',
		'bank'    => 'PL 12 3456 7890 1234 5678 9012 3456',
	]
];
```

## Wyłącz ochronę Csrf w Laravel

Dodaj koniecznie wykluczenie w **bootstrap/app.php** wymagane.

```php
$middleware->preventRequestForgery(except: [
    'webhooks/stripe',
]);
```

## Local tests Win

Zostaw okno terminala ze stripe listen otwarte. Upewnij się, że w bootstrap/app.php dodałeś wykluczenie dla webhooka **$middleware->preventRequestForgery(except: ['webhooks/stripe'])** (bez ukośnika na początku), inaczej terminal stripe listen pokaże status 419. Instalujesz klienta w **powershell** a uruchamiasz w **cmd** następnie pobierasz tymczasowy klucz z cmd i dodajesz do .env.

```sh
# W Powershell zainstaluj client Stripe
winget install Stripe.StripeCli

# Zaloguj w cmd (naciskasz Enter przekieruje na stronę z logowaniem stripe)
stripe login

# Uruchom i nie zamykaj cmd (pobierz klucz i dodaj do .env)
stripe listen --forward-to http://127.0.0.1:8000/webhooks/stripe --all-snapshot

# Lub te z listy
stripe listen --forward-to http://127.0.0.1:8000/webhooks/stripe --events checkout.session.completed,checkout.session.expired,payment_intent.amount_capturable_updated,payment_intent.succeeded,payment_intent.payment_failed,payment_intent.canceled,charge.refunded,charge.dispute.created

# Skopiuj tymczasowy klucz whsec_... z cmd do pliku .env do STRIPE_WEBHOOK_SECRET

# Uruchon w vscode
php artisan config:clear
php artisan serve

# Złóż zamówienie z http://127.0.0.1:8000 przez koszyk z płatnością Stripe i obserwuj statusy na cmd i w aplikacji!

# Testy
stripe trigger checkout.session.completed
stripe trigger invoice.paid
stripe trigger invoice.paid --add invoice:metadata.name="Jan Kowalski" --add invoice:metadata.message="Super projekt!"

# Test subscription renew z cmd client
# Pobierasz z json: sub_1UhthQRrks3JTcq3fF2nTma, cus_VjMQkYVS8dEQU, in_1UhtqzRrks3JTcq39jbaJEj
stripe subscriptions list --limit=1
stripe invoices create --customer="cus_VjMQkYVS8dEQU" --subscription="sub_1UhthQRrks3JTcq3fF2nTma"
stripe invoices pay in_1UhtqzRrks3JTcq39jbaJEj
```

## Jak Stripe naprawdę oznacza manual capture?

Gdy używasz capture_method => 'manual' w Stripe Checkout:

1. W evencie **checkout.session.completed** pole **$session->payment_status** ma wartość **'paid'**
   mimo że środki są tylko zablokowane, a nie pobrane.

```php
$stripe = new \Stripe\StripeClient('sk_test_TWOJ_KLUCZ_PRYWATNY');

// Zakładamy, że odebrałeś i zweryfikowałeś obiekt $event z webhooka
if ($event->type === 'checkout.session.completed') {

    // Obiekt sesji jest od razu dostępny w payloadzie webhooka
    $session = $event->data->object;

    // Bezpośredni odczyt payment_status (paid | unpaid | no_payment_required)
    $paymentStatus = $session->payment_status;

    switch ($paymentStatus) {
        case 'paid':
            // Płatność opłacona LUB zablokowana (requires_capture).
            // Jeśli używasz ręcznego przechwytywania, pobierz sesję z 'expand', aby upewnić się co do statusu:
            $expandedSession = $stripe->checkout->sessions->retrieve(
                $session->id,
                ['expand' => ['payment_intent']]
            );

            if (
               $expandedSession->payment_intent
               && $expandedSession->payment_intent->status === 'requires_capture'
            ) {
                // Środki tylko zablokowane (autoryzowane) — zapisz ID do późniejszego capture
                // Zapisz $paymentIntentId w bazie danych przy zamówieniu.
                $piId = $expandedSession->payment_intent->id;
            } else {
                // Środki już fizycznie pobrane (status 'succeeded')
                // Zapisz $paymentIntentId w bazie danych przy zamówieniu.
            }
            break;

        case 'no_payment_required':
            // Zamówienie za 0 zł (np. kupon 100% lub darmowy trial) — możesz od razu zrealizować
            // Brak paymentIntent tutaj
            break;

        case 'unpaid':
            // Metoda asynchroniczna (np. przelew SEPA) — środki jeszcze nie dotarły.
            // Czekaj na osobny webhook: 'checkout.session.async_payment_succeeded'
            break;
    }
}
```

2. Prawdziwa informacja o tym, że środki czekają na Twoje ręczne zatwierdzenie, przychodzi w obiekcie
   **PaymentIntent** tam pole **status** ma wartość **requires_capture** a Stripe wysyła event
   **payment_intent.amount_capturable_updated** a object paymentIntent ma atrybut **amount_capturable**.

3. Zdarzenie payment_intent.amount_capturable_updated jest wysyłane przez Stripe dokładnie wtedy,
   gdy środki na karcie klienta zostały pomyślnie zablokowane i czekają na ręczne zatwierdzenie (capture).
   W tym momencie obiekt **PaymentIntent** ma status **requires_capture** (Status: succeeded, processing or requires_capture).

### Session checkout

Zdarzenie checkout.session.completed zawiera obiekt sesji, który może mieć następujące statusy:

- payment_status: paid – płatność została pomyślnie zrealizowana ale może czekać na potwierdzenie! (np. karta kredytowa, portfel cyfrowy)
- payment_status: unpaid – płatność jeszcze nie została zrealizowana – dotyczy metod płatności z opóźnionym potwierdzeniem (np. przelewy bankowe, BLIK)
- payment_status: no_payment_required – nie wymagano płatności (np. przy 100% zniżce lub darmowym okresie próbnym)

Dlatego przy obsłudze zdarzenia checkout.session.completed warto sprawdzić pole payment_status, zanim zrealizujesz zamówienie.

Samo sprawdzenie payment_intent.succeeded nie jest wystarczające w przypadku Checkout, ponieważ:

- Sesja Checkout może zawierać płatności subskrypcyjne (mode: subscription), które używają obiektów Invoice zamiast PaymentIntent
- Sesja może mieć payment_status: unpaid nawet po wywołaniu checkout.session.completed (dla asynchronicznych metod płatności)
- W przypadku no_payment_required nie ma w ogóle powiązanego PaymentIntent

Zalecane podejście:

- Nasłuchuj checkout.session.completed i sprawdzaj pole payment_status na obiekcie sesji
- Dla asynchronicznych metod płatności dodatkowo nasłuchuj:
  checkout.session.async_payment_succeeded – gdy płatność zostanie potwierdzona
  checkout.session.async_payment_failed – gdy płatność nie powiedzie się

Sprawdzanie payment_intent.succeeded może być pomocne jako uzupełnienie, ale nie powinno zastępować obsługi zdarzeń na poziomie sesji Checkout.

### Payment mode session

mode: payment – tak, będzie powiązany PaymentIntent
mode: subscription – nie ma PaymentIntent bezpośrednio na sesji, zamiast tego mamy Invoice → PaymentIntent
mode: setup – nie ma PaymentIntent, jest SetupIntent

Prościej sprawdzić czy pole payment_intent na obiekcie sesji jest null czy nie:

jeśli payment_intent → nie null – masz do czynienia z PaymentIntent
jeśli subscription → nie null – masz do czynienia z subskrypcją
jeśli setup_intent → nie null – masz do czynienia z SetupIntent

### Manual capture Stripe AI

1. Przy użyciu manual capture (capture_method: manual) sytuacja jest bardziej złożona:

- checkout.session.completed odpala się po autoryzacji płatności, nie po jej przechwyceniu
- payment_status będzie miał wartość paid mimo że środki nie zostały jeszcze pobrane z karty klienta
- Faktyczne pobranie środków następuje dopiero po wywołaniu capture przez Ciebie

2. Przepływ przy manual capture:

- Klient kończy Checkout → checkout.session.completed (status: paid, ale tylko autoryzacja)
- payment_intent.amount_capturable_updated → środki gotowe do pobrania (teraz ustaw waiting, środki gotowe do pobrania)
- Ty decydujesz kiedy pobrać środki → wywołujesz capture na PaymentIntent
- payment_intent.succeeded → środki faktycznie pobrane

3. Warto pamiętać, że autoryzacja wygasa (zazwyczaj po 7 dniach dla kart,
   choć zależy od wystawcy), więc należy przechwycić środki przed tym terminem.

4. Zdarzenie payment_intent.amount_capturable_updated odpala się za każdym razem
   gdy zmienia się wartość pola amount_capturable na obiekcie PaymentIntent.

5. Dzieje się to w następujących sytuacjach:

- Po autoryzacji – gdy PaymentIntent przechodzi w status requires_capture, amount_capturable ustawia się na autoryzowaną kwotę
- Przy multicapture – gdy częściowo przechwycisz środki, amount_capturable zmniejsza się o przechwycona kwotę, co odpala to zdarzenie
- Przy incrementalnym zwiększeniu autoryzacji – gdy zwiększysz autoryzowaną kwotę


##  Webhook EFW / Chargeback

```php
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
			// Anuluje wszystkie aktywne subskrypcje tego oszusta, żeby Stripe nie ponowił płatności za miesiąc
			$subscriptions = $stripe->subscriptions->all([
				'customer' => $charge->customer,
				'status' => 'active',
			]);

			foreach ($subscriptions->data as $subscription) {
				$stripe->subscriptions->cancel($subscription->id);
			}

			Log::info("[StripeWebhookEFW] Usuwanie subscrypcji {$charge->customer} powiązanych z EFW.");

			// Tutaj zablokuj konto użytkownika w Laravelu (jak posiadasz)
			// Np. znajdź użytkownika po $charge->customer i zablokuj mu dostęp / oznacz subskrypcję jako nieaktywną:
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
```

## Test subscription local (command)

```php
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Stripe\StripeClient;
use Throwable;

class TestStripeRenewal extends Command
{
	/**
	 * Nazwa i sygnatura komendy w konsoli.
	 */
	protected $signature = 'stripe:test-renewal {--sub= : Opcjonalne ID konkretnej subskrypcji (sub_...)}';

	/**
	 * Opis komendy.
	 */
	protected $description = 'Tworzy i opłaca fakturę odnowienia dla ostatniej subskrypcji w Stripe (tryb testowy)';

	public function handle(): int
	{
		if (app()->isProduction()) {
			$this->error('Tej komendy nie można uruchamiać na środowisku produkcyjnym!');
			return self::FAILURE;
		}

		$secret = config('donations.stripe.secret') ?? config('services.stripe.secret');

		if (empty($secret)) {
			$this->error('Brak klucza Stripe Secret w konfiguracji.');
			return self::FAILURE;
		}

		$stripe = new StripeClient($secret);

		try {
			$subscriptionId = $this->option('sub');

			if ($subscriptionId) {
				$subscription = $stripe->subscriptions->retrieve($subscriptionId);
			} else {
				$this->info('Pobieranie ostatniej subskrypcji ze Stripe...');
				$subscriptions = $stripe->subscriptions->all(['limit' => 1]);

				if (empty($subscriptions->data)) {
					$this->warn('Brak jakichkolwiek subskrypcji na koncie testowym Stripe.');
					return self::FAILURE;
				}

				$subscription = $subscriptions->data[0];
			}

			$customerId = is_string($subscription->customer)
				? $subscription->customer
				: $subscription->customer->id;

			$this->line("Znaleziono subskrypcję: <info>{$subscription->id}</info> (Klient: <info>{$customerId}</info>)");

			// 1. Tworzenie nowej faktury dla tej subskrypcji
			$this->info('Tworzenie faktury odnowienia...');
			$invoice = $stripe->invoices->create([
				'customer' => $customerId,
				'subscription' => $subscription->id,
			]);

			$this->line("Utworzono fakturę: <info>{$invoice->id}</info>");

			// 2. Opłacenie faktury (wyzwala webhook invoice.paid)
			$this->info('Opłacanie faktury...');
			$paidInvoice = $stripe->invoices->pay($invoice->id);

			$this->newLine();
			$this->info("Sukces! Faktura {$paidInvoice->id} została opłacona (status: {$paidInvoice->status}).");
			$this->comment('Sprawdź okno z działającym "stripe listen" oraz panel moderacji.');

			return self::SUCCESS;
		} catch (Throwable $e) {
			$this->error('Błąd Stripe API: ' . $e->getMessage());
			return self::FAILURE;
		}
	}
}
```
