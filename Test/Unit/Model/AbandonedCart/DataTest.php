<?php

namespace Yotpo\SmsBump\Test\Unit\Model\AbandonedCart;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use Yotpo\SmsBump\Model\AbandonedCart\Data;

/**
 * Restore token generation, storage, lookup and expiry
 */
class DataTest extends TestCase
{
    const QUOTE_ID = 42;

    /**
     * @var AdapterInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $connection;

    /**
     * @var Select|\PHPUnit\Framework\MockObject\MockObject
     */
    private $select;

    /**
     * @var Data
     */
    private $data;

    protected function setUp(): void
    {
        $this->select = $this->createMock(Select::class);
        $this->select->method('from')->willReturnSelf();
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($this->select);
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(function ($value) {
            return hash_hmac('sha256', $value, 'test-key');
        });
        $this->data = (new ObjectManager($this))->getObject(Data::class, [
            'resourceConnection' => $resourceConnection,
            'encryptor' => $encryptor,
        ]);
    }

    public function testNewTokenIsKeyedHashAndOnlyItsSha256IsStored()
    {
        $this->select->method('where')->willReturnSelf();
        $this->connection->method('fetchOne')->willReturn(false);
        $expectedToken = hash_hmac('sha256', Data::QUOTE_TOKEN_PREFIX . self::QUOTE_ID, 'test-key');
        $this->connection->expects($this->once())->method('insertOnDuplicate')->with(
            'yotpo_abandoned_cart',
            $this->callback(function ($row) use ($expectedToken) {
                return $row['quote_id'] === self::QUOTE_ID
                    && $row['quote_token'] === hash('sha256', $expectedToken)
                    && $row['quote_token'] !== $expectedToken;
            })
        );

        $token = $this->data->getOrCreateQuoteToken($this->createQuote(), 'guest@example.com');

        $this->assertSame($expectedToken, $token);
        $this->assertTrue($this->data->isValidQuoteToken($token));
    }

    public function testTokenIsStableAndNotRewrittenWhenAlreadyStored()
    {
        $this->select->method('where')->willReturnSelf();
        $token = hash_hmac('sha256', Data::QUOTE_TOKEN_PREFIX . self::QUOTE_ID, 'test-key');
        $this->connection->method('fetchOne')->willReturn(hash('sha256', $token));
        $this->connection->expects($this->never())->method('insertOnDuplicate');

        $first = $this->data->getOrCreateQuoteToken($this->createQuote(), 'guest@example.com');
        $second = $this->data->getOrCreateQuoteToken($this->createQuote(), 'guest@example.com');

        $this->assertSame($token, $first);
        $this->assertSame($first, $second);
    }

    public function testOldStoredTokenIsReplaced()
    {
        $this->select->method('where')->willReturnSelf();
        $this->connection->method('fetchOne')->willReturn('17970125836b1c3c674daf3');
        $this->connection->expects($this->once())->method('insertOnDuplicate');

        $this->data->getOrCreateQuoteToken($this->createQuote(), 'guest@example.com');
    }

    public function testOldMethodNameStillReturnsTheToken()
    {
        $this->select->method('where')->willReturnSelf();
        $token = hash_hmac('sha256', Data::QUOTE_TOKEN_PREFIX . self::QUOTE_ID, 'test-key');
        $this->connection->method('fetchOne')->willReturn(hash('sha256', $token));

        $this->assertSame(
            $token,
            $this->data->updateAbandonedCartDataAndReturnToken($this->createQuote(), 'guest@example.com')
        );
    }

    public function testLookupUsesTheSha256OfTheToken()
    {
        $this->select->expects($this->once())->method('where')
            ->with('quote_token = ?', hash('sha256', 'some-token'))
            ->willReturnSelf();
        $this->connection->method('fetchOne')->willReturn('7');

        $this->assertSame('7', $this->data->getQuoteId('some-token'));
    }

    /**
     * @return array
     */
    public static function tokenProvider()
    {
        return [
            'keyed hash' => [str_repeat('a1', 32), true],
            'old time based token' => ['17970125836b1c3c674daf3', false],
            'uppercase hex' => [str_repeat('A1', 32), false],
            'too short' => [str_repeat('a', 63), false],
            'too long' => [str_repeat('a', 65), false],
            'empty' => ['', false],
            'null' => [null, false],
            'array' => [[str_repeat('a1', 32)], false],
        ];
    }

    /**
     * @dataProvider tokenProvider
     * @param mixed $token
     * @param bool $expected
     */
    public function testIsValidQuoteToken($token, $expected)
    {
        $this->assertSame($expected, $this->data->isValidQuoteToken($token));
    }

    /**
     * @return array
     */
    public static function expiryProvider()
    {
        return [
            'updated yesterday' => [1, null, false],
            'updated 29 days ago' => [29, null, false],
            'updated 31 days ago' => [31, null, true],
            'no updated_at, created yesterday' => [null, 1, false],
            'no updated_at, created 40 days ago' => [null, 40, true],
            'no dates' => [null, null, true],
        ];
    }

    /**
     * @dataProvider expiryProvider
     * @param int|null $updatedDaysAgo
     * @param int|null $createdDaysAgo
     * @param bool $expected
     */
    public function testIsQuoteTokenExpired($updatedDaysAgo, $createdDaysAgo, $expected)
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getUpdatedAt', 'getCreatedAt'])->getMock();
        $quote->method('getUpdatedAt')->willReturn($this->daysAgo($updatedDaysAgo));
        $quote->method('getCreatedAt')->willReturn($this->daysAgo($createdDaysAgo));

        $this->assertSame($expected, $this->data->isQuoteTokenExpired($quote));
    }

    /**
     * @return Quote|\PHPUnit\Framework\MockObject\MockObject
     */
    private function createQuote()
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId'])->getMock();
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $quote->method('getStoreId')->willReturn(1);
        return $quote;
    }

    /**
     * @param int|null $days
     * @return string|null
     */
    private function daysAgo($days)
    {
        return $days === null ? null : gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }
}
