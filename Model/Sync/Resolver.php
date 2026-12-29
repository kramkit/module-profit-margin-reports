<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use KramKit\ProfitMarginReports\Model\Cost\Allocator;
use KramKit\ProfitMarginReports\Model\Cost\Matcher;
use KramKit\ProfitMarginReports\Model\DocumentReader;
use KramKit\ProfitMarginReports\Model\Period;
use Magento\Framework\Exception\LocalizedException;

/** A campaign's spend is observed. Its distribution is always a merchant-selected rule. */
class Resolver
{
    /**
     * Resolve financial documents and use the report's exact allocation policy.
     *
     * @param Matcher $matcher
     * @param DocumentReader $reader
     * @param Allocator $allocator
     */
    public function __construct(
        private readonly Matcher $matcher,
        private readonly DocumentReader $reader,
        private readonly Allocator $allocator
    ) {
    }

    /**
     * Share one invoice snapshot across all campaigns for a day.
     *
     * @param int $store
     * @param array $config
     * @param array $event
     * @param array|null $sales
     */
    public function resolve(int $store, #[\SensitiveParameter] array $config, array $event, ?array &$sales): array
    {
        $override = $config['matches'][$event['id']] ?? null;
        if ($override !== null) {
            if (!is_string($override) || trim($override) === '') {
                throw new LocalizedException(__('Set a valid document number for this event.'));
            }
            $event = [
                'type' => $event['type'], 'document' => $override, 'currency' => $event['currency'],
                'amount' => $event['amount']
            ];
            $rule = 'explicit';
        } elseif (isset($event['campaign'])) {
            $rule = $config['campaigns'][$event['campaign']] ?? $config['ad_rule'];
            if (!is_string($rule) || ($rule !== 'store' && !preg_match('/^coupon:.+$/uD', $rule))) {
                throw new LocalizedException(__('Choose a campaign allocation rule or a specific invoice.'));
            }
            $period = new Period($event['date'], $event['date'], $config['timezone']);
            $sales ??= $this->reader->invoiceSales($store, $period);
            return $this->campaign($sales, $event, $rule);
        } else {
            $rule = empty($event['transactions']) ? 'shipment' : 'transaction';
        }
        $event += ['document' => '', 'order' => '', 'shipment' => '', 'transaction' => '', 'tracking' => ''];
        if (empty($event['transactions']) && $event['document'] === '' && $event['order'] === ''
            && $event['shipment'] === '' && $event['tracking'] === ''
        ) {
            throw new LocalizedException(__('No matching reference was supplied. Assign this event to a document.'));
        }
        $document = $this->matcher->match($store, $event);
        return ['rule' => $rule, 'targets' => [(int)$document['entity_id'] => [
            'document' => (string)$document['increment_id'], 'amount' => $event['amount']
        ]]];
    }

    /**
     * Only allocate to positive, paid merchandise in the same currency.
     *
     * @param array $sales
     * @param array $event
     * @param string $rule
     */
    private function campaign(array $sales, array $event, string $rule): array
    {
        $lines = [];
        foreach ($sales as $id => $invoice) {
            if (($rule !== 'store' && $invoice['coupon'] !== substr($rule, 7))
                || bccomp($invoice['sales'], '0', 4) <= 0
            ) {
                continue;
            }
            if ($invoice['currency'] !== $event['currency']) {
                throw new LocalizedException(__('Campaign and invoice currencies differ. Review the allocation.'));
            }
            $lines[] = [
                'row_id' => $id, 'subtotal' => $invoice['sales'], 'discount' => '0', 'compensation' => '0',
                'qty' => '1', 'weight' => null
            ];
        }
        if (!$lines) {
            throw new LocalizedException(__('No eligible paid merchandise for this campaign day.'));
        }
        $split = $this->allocator->split($event['amount'], $lines, 'sales');
        $targets = [];
        foreach ($split['shares'] as $id => $amount) {
            $targets[$id] = ['document' => $sales[$id]['number'], 'amount' => $amount];
        }
        return ['rule' => $rule === 'store' ? 'store_sales' : 'coupon_sales', 'targets' => $targets];
    }
}
