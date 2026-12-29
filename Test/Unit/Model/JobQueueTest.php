<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Index\Book;
use KramKit\ProfitMarginReports\Model\Index\Coverage;
use KramKit\ProfitMarginReports\Model\Index\Storage;
use KramKit\ProfitMarginReports\Model\Job\Queue;
use KramKit\ProfitMarginReports\Model\Sync\Journal;
use KramKit\ProfitMarginReports\Model\Sync\Settings;
use KramKit\ProfitMarginReports\Model\Sync\Statement;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JobQueueTest extends TestCase
{
    public function testCloseRequestPersistsTheExactReviewAndReturnsSafeReceipt(): void
    {
        $digest = str_repeat('b', 64);
        $request = ['edition_id' => 23, 'digest' => $digest, 'actor' => 'cli:reviewer', 'note' => 'Révision mensuelle'];
        $json = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $row = [
            'job_id' => '19', 'store_id' => '2', 'operation' => 'close', 'status' => Queue::QUEUED,
            'request' => $json, 'attempts' => '0', 'result_id' => null, 'failure_code' => null,
            'queued_at' => '2026-02-03 11:02:03', 'started_at' => null, 'finished_at' => null
        ];
        $storage = $this->createMock(Storage::class);
        $db = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $book = $this->createMock(Book::class);
        $book->expects(self::once())->method('header')->with(2, 23)->willReturn(['digest' => $digest]);
        $storage->method('atomic')->willReturnCallback(static fn (callable $work): array => $work());
        $storage->method('db')->willReturn($db);
        $storage->method('table')->with('job')->willReturn('job_table');
        $db->method('select')->willReturn($select);
        $select->method('from')->with('job_table')->willReturnSelf();
        $key = hash('sha256', '2:close:' . $json);
        $select->method('where')->with('request_key = ?', $key)->willReturnSelf();
        $db->expects(self::once())->method('insertOnDuplicate')->with(
            'job_table',
            self::callback(static fn (array $data) => $data['request_key'] === $key && $data['request'] === $json),
            ['request_key']
        )->willReturn(1);
        $db->method('fetchRow')->with($select)->willReturn($row);
        $queue = new Queue($storage, $book, $this->coverage($storage));

        $receipt = $queue->close(2, 23, $digest, 'cli:reviewer', 'Révision mensuelle');

        self::assertSame(19, $receipt['job_id']);
        self::assertSame(['edition_id' => 23], $receipt['target']);
        self::assertSame(Queue::QUEUED, $receipt['status']);
        self::assertArrayNotHasKey('request', $receipt);
        self::assertStringNotContainsString('reviewer', json_encode($receipt, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('missingReview')]
    public function testRejectsInvalidApprovalInputsBeforeQueueing(string $digest, string $actor, string $note): void
    {
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::never())->method('atomic');
        $book = $this->createMock(Book::class);
        $book->expects(self::never())->method('header');
        $queue = new Queue($storage, $book, $this->coverage($storage));

        $this->expectException(InvalidArgumentException::class);
        $queue->close(2, 23, $digest, $actor, $note);
    }

    public static function missingReview(): array
    {
        $digest = str_repeat('b', 64);
        return [
            'missing digest' => ['', 'cli:reviewer', 'Review'],
            'uppercase digest' => [strtoupper($digest), 'cli:reviewer', 'Review'],
            'missing actor' => [$digest, 'cli:', 'Review'],
            'blank note' => [$digest, 'cli:reviewer', '  '],
            'control code in note' => [$digest, 'cli:reviewer', "Monthly\nReview"]
        ];
    }

    public function testRejectsADigestFromADifferentReport(): void
    {
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::never())->method('atomic');
        $book = $this->createMock(Book::class);
        $book->expects(self::once())->method('header')->with(2, 23)->willReturn(['digest' => str_repeat('b', 64)]);
        $queue = new Queue($storage, $book, $this->coverage($storage));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('digest does not match');
        $queue->close(2, 23, str_repeat('c', 64), 'cli:reviewer', 'April reconciliation');
    }

    private function coverage(Storage $storage): Coverage
    {
        return new Coverage(
            $storage,
            $this->createStub(Settings::class),
            $this->createStub(Journal::class),
            $this->createStub(Statement::class)
        );
    }
}
