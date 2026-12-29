<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Magento\Framework\Exception\LocalizedException;

/** Sign off one immutable report. Later charges remain available to a new live or indexed report. */
class PeriodClose
{
    /**
     * @param Storage $storage
     * @param Book $book
     * @param Builder $builder
     * @param Coverage $coverage
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Book $book,
        private readonly Builder $builder,
        private readonly Coverage $coverage
    ) {
    }

    /**
     * Validate and approve an explicit past-period edition. Retries never replace approval metadata.
     *
     * @param int $store
     * @param int $id
     * @param string $digest
     * @param string $actor
     * @param string $note
     */
    public function approve(int $store, int $id, string $digest, string $actor, string $note): array
    {
        $this->storage->timezone($store);
        $this->coverage->operator($actor);
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 255 || preg_match('/[[:cntrl:]]/u', $note) !== 0
            || !preg_match('/\A[a-f0-9]{64}\z/', $digest)
        ) {
            throw new InvalidArgumentException((string)__('Provide the reviewed digest and a valid approval note.'));
        }
        return $this->storage->atomic(function () use ($store, $id, $digest, $actor, $note): array {
            $edition = $this->book->header($store, $id);
            if (!hash_equals($edition['digest'], $digest)) {
                throw new LocalizedException(__('The digest does not match the reviewed report.'));
            }
            if ($edition['state'] === 'closed') {
                return $edition;
            }
            $today = new DateTimeImmutable('today', new DateTimeZone($edition['timezone']));
            if ($edition['to_day'] >= $today->format('Y-m-d') || $edition['state'] !== 'ready') {
                throw new LocalizedException(__('Close only a completed past period with all required costs.'));
            }
            $db = $this->storage->db();
            $table = $this->storage->table('edition');
            // The per-store writer lock serializes approvals before the first consistent read.
            // A locking range scan here would also wait for unrelated unfinished report builds.
            $overlap = $db->select()->from($table, ['edition_id'])->where('store_id = ?', $store)
                ->where('state = ?', 'closed')->where('from_day <= ?', $edition['to_day'])
                ->where('to_day >= ?', $edition['from_day'])->limit(1);
            if ($db->fetchOne($overlap)) {
                throw new LocalizedException(__('An approved period already covers one or more of these days.'));
            }
            $proofs = $this->coverage->proofs($store, $edition['required_days']);
            $this->builder->validate($edition);
            $affected = $db->update($table, [
                'state' => 'closed', 'approved_by' => $actor, 'note' => $note,
                'closed_at' => gmdate('Y-m-d H:i:s'),
                'evidence' => json_encode([
                    'policy' => Builder::POLICY, 'currency' => 'historical_base', 'returns' => 'actual',
                    'source_digest' => $digest, 'statements' => $proofs
                ], JSON_THROW_ON_ERROR)
            ], ['edition_id = ?' => $id, 'store_id = ?' => $store, 'state = ?' => 'ready']);
            if ($affected !== 1) {
                throw new LocalizedException(__('Reload the report and check its approval status.'));
            }
            return $this->book->header($store, $id);
        }, $store);
    }
}
