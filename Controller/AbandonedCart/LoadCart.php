<?php

namespace Yotpo\SmsBump\Controller\AbandonedCart;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\Page;
use Yotpo\SmsBump\Model\CustomerSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Quote\Model\QuoteRepository;
use Magento\Checkout\Model\Type\Onepage;
use Magento\Checkout\Model\DefaultConfigProvider;
use Yotpo\SmsBump\Model\Session as YotpoSmsBumpSession;
use Yotpo\SmsBump\Model\AbandonedCart\Data as AbandonedCartData;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * LoadCart - Reload cart and direct to checkout step
 */
class LoadCart implements ActionInterface
{
    const NO_ACTIVE_QUOTE = "Quote not found";

    const MAX_FAILED_ATTEMPTS = 10;

    const FAILED_ATTEMPTS_WINDOW_SECONDS = 3600;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;
    /**
     * @var Request
     */
    protected $request;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var QuoteRepository
     */
    private $quoteRepository;

    /**
     * @var RedirectFactory
     */
    protected $resultRedirectFactory;

    /**
     * @var Onepage
     */
    protected $onepage;

    /**
     * @var CustomerSession
     */
    protected $customerSession;

    /**
     * @var RedirectInterface
     */
    protected $redirect;

    /**
     * @var DefaultConfigProvider
     */
    protected $defaultConfigProvider;

    /**
     * @var YotpoSmsBumpSession
     */
    protected $yotpoSmsBumpSession;

    /**
     * @var AbandonedCartData
     */
    protected $abandonedCartData;

    /**
     * @var MessageManagerInterface
     */
    private $messageManager;

    /**
     * LoadCart constructor.
     * @param Context $context
     * @param Request $request
     * @param CheckoutSession $checkoutSession
     * @param QuoteRepository $quoteRepository
     * @param RedirectFactory $resultRedirectFactory
     * @param Onepage $onepage
     * @param CustomerSession $customerSession
     * @param DefaultConfigProvider $defaultConfigProvider
     * @param YotpoSmsBumpSession $yotpoSmsBumpSession
     * @param AbandonedCartData $abandonedCartData
     * @param MessageManagerInterface $messageManager
     */
    public function __construct(
        Context $context,
        Request $request,
        CheckoutSession $checkoutSession,
        QuoteRepository $quoteRepository,
        RedirectFactory $resultRedirectFactory,
        Onepage $onepage,
        CustomerSession $customerSession,
        DefaultConfigProvider $defaultConfigProvider,
        YotpoSmsBumpSession $yotpoSmsBumpSession,
        AbandonedCartData $abandonedCartData,
        MessageManagerInterface $messageManager,
        CacheInterface $cache,
        RemoteAddress $remoteAddress
    ) {
        $this->redirect = $context->getRedirect();
        $this->request = $request;
        $this->checkoutSession = $checkoutSession;
        $this->quoteRepository = $quoteRepository;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->onepage = $onepage;
        $this->customerSession = $customerSession;
        $this->defaultConfigProvider = $defaultConfigProvider;
        $this->yotpoSmsBumpSession = $yotpoSmsBumpSession;
        $this->abandonedCartData = $abandonedCartData;
        $this->messageManager = $messageManager;
        $this->cache = $cache;
        $this->remoteAddress = $remoteAddress;
    }

    /**
     * @return ResponseInterface|Redirect|ResultInterface|Page
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function execute()
    {
        $resultPage = $this->resultRedirectFactory->create();
        $originRequestParams = $this->request->getParams();
        $redirectionRequestParamsArray = ['_query' => $originRequestParams];

        if ($this->getFailedAttempts() >= self::MAX_FAILED_ATTEMPTS) {
            $this->messageManager->addErrorMessage(self::NO_ACTIVE_QUOTE);
            return $resultPage->setPath('/');
        }

        $yotpoQuoteToken = $this->request->getParam('yotpoQuoteToken', null);
        if (!$this->abandonedCartData->isValidQuoteToken($yotpoQuoteToken)) {
            $this->registerFailedAttempt();
            $this->messageManager->addErrorMessage(self::NO_ACTIVE_QUOTE);
            return $resultPage->setPath('/', $redirectionRequestParamsArray);
        }

        $abandonedCartQuoteId = (int)$this->abandonedCartData->getQuoteId($yotpoQuoteToken);
        if (!$abandonedCartQuoteId) {
            $this->registerFailedAttempt();
            $this->messageManager->addErrorMessage(self::NO_ACTIVE_QUOTE);
            return $resultPage->setPath('/', $redirectionRequestParamsArray);
        }

        $abandonedQuote = $this->quoteRepository->get($abandonedCartQuoteId);
        /** @phpstan-ignore-next-line */
        if (!$abandonedQuote || !$abandonedQuote->getId() || !$abandonedQuote->getIsActive()
            || $this->abandonedCartData->isQuoteTokenExpired($abandonedQuote)
        ) {
            $this->messageManager->addErrorMessage(self::NO_ACTIVE_QUOTE);
            return $resultPage->setPath('/', $redirectionRequestParamsArray);
        }

        $customerSessionCustomer = $this->customerSession->getCustomer();
        $isLoggedInCustomerDifferent = false;
        if ($customerSessionCustomer) {
            $customerEmail = $customerSessionCustomer->getEmail();
            $abandonedQuoteCustomerEmail = $abandonedQuote->getCustomer()->getEmail();
            if ($customerEmail !== $abandonedQuoteCustomerEmail) {
                $isLoggedInCustomerDifferent = true;
                $this->customerSession->logoutCustomer();
            }
        }

        /** @phpstan-ignore-next-line */
        if ($abandonedQuote->getCustomerId()) {
            $this->yotpoSmsBumpSession->start();
            $this->yotpoSmsBumpSession->setData('yotpoQuoteToken', $abandonedCartQuoteId);
            if ($isLoggedInCustomerDifferent) {
                return $resultPage->setPath('customer/account/login', $redirectionRequestParamsArray);
            }
        }

        $isValidQuote = $this->abandonedCartData->setQuoteData($abandonedCartQuoteId);
        if (!$isValidQuote) {
            return $resultPage->setPath('/', $redirectionRequestParamsArray);
        }

        $this->checkoutSession->setQuoteId($abandonedCartQuoteId);
        $resultPage->setPath('checkout/cart', $redirectionRequestParamsArray);
        $resultPage->setHeader('Yotpo-Abandoned-Cart', 'true');
        return $resultPage;
    }

    /**
     * @return int
     */
    private function getFailedAttempts()
    {
        return (int)$this->cache->load($this->getFailedAttemptsCacheKey());
    }

    /**
     * @return void
     */
    private function registerFailedAttempt()
    {
        $this->cache->save(
            (string)($this->getFailedAttempts() + 1),
            $this->getFailedAttemptsCacheKey(),
            [],
            self::FAILED_ATTEMPTS_WINDOW_SECONDS
        );
    }

    /**
     * @return string
     */
    private function getFailedAttemptsCacheKey()
    {
        return 'yotpo_abandoned_cart_failed_' . hash('sha256', (string)$this->remoteAddress->getRemoteAddress());
    }
}
