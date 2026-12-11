<?php

namespace Yotpo\SmsBump\Model\AbandonedCart;

use Magento\Checkout\Model\Type\Onepage;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteRepository;
use Magento\Framework\Exception\SessionException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Store\Model\App\Emulation as AppEmulation;
use Yotpo\Core\Model\AbstractJobs;
use Yotpo\SmsBump\Model\Session as YotpoSmsBumpSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;

/**
 * Class Data - Sets quote data of abandoned cart
 */
class Data extends AbstractJobs
{
    /**
     * Restore tokens are a keyed SHA-256 hash in hex. Older tokens were time based and guessable.
     */
    const QUOTE_TOKEN_PATTERN = '/^[a-f0-9]{64}$/';

    const QUOTE_TOKEN_PREFIX = 'yotpo_abandoned_cart:';

    const QUOTE_TOKEN_LIFETIME_DAYS = 30;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var QuoteRepository
     */
    protected $quoteRepository;

    /**
     * @var Onepage
     */
    protected $onepage;

    /**
     * @var YotpoSmsBumpSession
     */
    protected $yotpoSmsBumpSession;

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * @var AppEmulation
     */
    protected $appEmulation;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * Data constructor.
     * @param CheckoutSession $checkoutSession
     * @param QuoteRepository $quoteRepository
     * @param Onepage $onepage
     * @param YotpoSmsBumpSession $yotpoSmsBumpSession
     * @param ResourceConnection $resourceConnection
     * @param AppEmulation $appEmulation
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        CheckoutSession $checkoutSession,
        QuoteRepository $quoteRepository,
        Onepage $onepage,
        YotpoSmsBumpSession $yotpoSmsBumpSession,
        ResourceConnection $resourceConnection,
        AppEmulation $appEmulation,
        EncryptorInterface $encryptor
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->quoteRepository = $quoteRepository;
        $this->onepage = $onepage;
        $this->yotpoSmsBumpSession = $yotpoSmsBumpSession;
        $this->encryptor = $encryptor;
        parent::__construct($appEmulation, $resourceConnection);
    }

    /**
     * @return mixed|null
     */
    public function getYotpoQuoteToken()
    {
        return $this->yotpoSmsBumpSession->getData('yotpoQuoteToken');
    }

    /**
     * @param int $quoteId
     * @return bool
     * @throws NoSuchEntityException
     * @throws SessionException
     */
    public function setQuoteData($quoteId)
    {
        /** @var Quote $abandonedQuote */
        $abandonedQuote = $this->quoteRepository->get($quoteId);
        /** @phpstan-ignore-next-line */
        if (!$abandonedQuote || !$abandonedQuote->getId() || !$abandonedQuote->getIsActive()) {
            return false;
        }
        $this->checkoutSession->start();
        $this->onepage->setQuote($abandonedQuote);
        /** @phpstan-ignore-next-line */
        $abandonedQuote->setIsActive(true)->setReservedOrderId(null);
        $this->quoteRepository->save($abandonedQuote);
        $this->checkoutSession->replaceQuote($abandonedQuote);
        return true;
    }

    /**
     * @param string $quoteToken
     * @return string
     */
    public function getQuoteId($quoteToken)
    {
        $connection = $this->resourceConnection->getConnection();
        $query = $connection->select()->from(
            ['e' => $this->resourceConnection->getTableName('yotpo_abandoned_cart')],
            'e.quote_id'
        )->where(
            'quote_token = ?',
            hash('sha256', (string)$quoteToken)
        );
        return $connection->fetchOne($query);
    }

    /**
     * @param string $quoteId
     * @return string
     */
    public function getQuoteToken($quoteId)
    {
        $connection = $this->resourceConnection->getConnection();
        $query = $connection->select()->from(
            ['e' => $this->resourceConnection->getTableName('yotpo_abandoned_cart')],
            'e.quote_token'
        )->where(
            'quote_id = ?',
            $quoteId
        );
        return $connection->fetchOne($query);
    }

    /**
     * Returns the restore token for the quote. It is a keyed hash of the quote ID, so it stays the same
     * across checkout syncs and cannot be guessed. Only a SHA-256 hash of it is stored.
     *
     * @param Quote $quote
     * @param string $email
     * @return string
     */
    public function getOrCreateQuoteToken($quote, $email)
    {
        $quoteToken = $this->encryptor->hash(self::QUOTE_TOKEN_PREFIX . $quote->getId());
        $storedToken = hash('sha256', $quoteToken);
        if ($this->getQuoteToken($quote->getId()) !== $storedToken) {
            $abandonedData[] = [
                'quote_id'      =>  $quote->getId(),
                'store_id'      =>  $quote->getStoreId(),
                'email'         =>  $email,
                'quote_token'   =>  $storedToken
            ];
            $this->insertOnDuplicate('yotpo_abandoned_cart', $abandonedData);
        }

        return $quoteToken;
    }

    /**
     * @deprecated Use getOrCreateQuoteToken()
     * @param Quote $quote
     * @param string $email
     * @return string
     */
    public function updateAbandonedCartDataAndReturnToken($quote, $email)
    {
        return $this->getOrCreateQuoteToken($quote, $email);
    }

    /**
     * @param Quote $quote
     * @return bool
     */
    public function isQuoteTokenExpired($quote)
    {
        $lastUpdate = $quote->getUpdatedAt() ?: $quote->getCreatedAt();
        $lastUpdateTime = $lastUpdate ? strtotime($lastUpdate) : false;

        return !$lastUpdateTime || $lastUpdateTime < time() - self::QUOTE_TOKEN_LIFETIME_DAYS * 86400;
    }

    /**
     * @param mixed $quoteToken
     * @return bool
     */
    public function isValidQuoteToken($quoteToken)
    {
        return is_string($quoteToken) && preg_match(self::QUOTE_TOKEN_PATTERN, $quoteToken) === 1;
    }
}
