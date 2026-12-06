<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Stripe\StripeClient;
use Throwable;

// Dla localnego Strip cli do testowania przepływu webhooka (odnowienie subskrypcji)
class TestStripeRenewal extends Command
{
	protected $signature = 'stripe:test-renewal {--sub= : Opcjonalne ID konkretnej subskrypcji (sub_...)}';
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
