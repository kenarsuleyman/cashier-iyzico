<?php

namespace CashierIyzico\Console;

use CashierIyzico\Cashier;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Lists the iyzico subscription products and pricing plans with their reference codes.
 */
#[AsCommand(name: 'cashier:plans')]
class PlansCommand extends Command
{
    protected $signature = 'cashier:plans';

    protected $description = 'List iyzico subscription products and pricing plans';

    public function handle(): int
    {
        $rows = [];
        $page = 1;

        do {
            $response = Cashier::iyzico()->get('/v2/subscription/products', ['page' => $page, 'count' => 100]);
            $data = $response['data'] ?? [];

            foreach ($data['items'] ?? [] as $product) {
                foreach ($product['pricingPlans'] ?? [[]] as $plan) {
                    $rows[] = [
                        $product['name'] ?? '',
                        $product['referenceCode'] ?? '',
                        $plan['name'] ?? '-',
                        $plan['referenceCode'] ?? '-',
                        isset($plan['price']) ? $plan['price'].' '.($plan['currencyCode'] ?? '') : '-',
                        isset($plan['paymentInterval']) ? ($plan['paymentIntervalCount'] ?? 1).' x '.$plan['paymentInterval'] : '-',
                        $plan['trialPeriodDays'] ?? 0,
                        $plan['status'] ?? '-',
                    ];
                }
            }

            $page++;
        } while ($page <= (int) ($data['pageCount'] ?? 1));

        if ($rows === []) {
            $this->components->info('No subscription products found.');

            return self::SUCCESS;
        }

        $this->table(['Product', 'Product reference', 'Plan', 'Plan reference', 'Price', 'Interval', 'Trial days', 'Status'], $rows);

        return self::SUCCESS;
    }
}
