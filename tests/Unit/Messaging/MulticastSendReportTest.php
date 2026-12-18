<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Messaging;

use Iterator;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class MulticastSendReportTest extends TestCase
{
    #[DataProvider('unknownTokenErrors')]
    public function testItReturnsUnknownTokens(MessagingException $error): void
    {
        $target1 = MessageTarget::with('TOKEN', 'token-from-another-project-1');
        $target2 = MessageTarget::with(MessageTarget::TOKEN, 'token-from-another-project-2');
        $report = MulticastSendReport::withItems([
            SendReport::failure($target1, $error),
            SendReport::failure($target2, $error),
        ]);

        $this->assertSame(['token-from-another-project-1', 'token-from-another-project-2'], $report->unknownTokens());
    }

    public function testItReturnsMultipleValidAndInvalidTokens(): void
    {
        $report = MulticastSendReport::withItems([
            SendReport::success(MessageTarget::with(MessageTarget::TOKEN, 'valid-1'), ['name' => '1']),
            SendReport::success(MessageTarget::with(MessageTarget::TOKEN, 'valid-2'), ['name' => '2']),
            SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'invalid-1'), new InvalidMessage('INVALID registration TOKEN')),
            SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, 'invalid-2'), new InvalidMessage('The registration token is not a valid FCM registration token')),
        ]);

        $this->assertSame(['valid-1', 'valid-2'], $report->validTokens());
        $this->assertSame(['invalid-1', 'invalid-2'], $report->invalidTokens());
    }

    /**
     * @return Iterator<string, array{MessagingException}>
     */
    public static function unknownTokenErrors(): Iterator
    {
        yield 'not found' => [new NotFound('Not found')];
        yield 'sender ID mismatch' => [new SenderIdMismatch('SenderId mismatch')];
    }
}
