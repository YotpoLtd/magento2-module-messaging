<?php

namespace Yotpo\SmsBump\Test\Unit\Controller\AbandonedCart;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteRepository;
use PHPUnit\Framework\TestCase;
use Yotpo\SmsBump\Controller\AbandonedCart\LoadCart;
use Yotpo\SmsBump\Model\AbandonedCart\Data as AbandonedCartData;

/**
 * Restore link refuses bad, unknown and expired tokens
 */
class LoadCartTest extends TestCase
{
    const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private $request;
    private $abandonedCartData;
    private $quoteRepository;
    private $checkoutSession;
    private $redirect;
    private $loadCart;

    protected function setUp(): void
    {
        $this->request = $this->createMock(Request::class);
        $this->request->method('getParams')->willReturn([]);
        $this->request->method('getParam')->with('yotpoQuoteToken')->willReturn(self::TOKEN);
        $this->abandonedCartData = $this->createMock(AbandonedCartData::class);
        $this->quoteRepository = $this->createMock(QuoteRepository::class);
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);

        $this->loadCart = (new ObjectManager($this))->getObject(LoadCart::class, [
            'request' => $this->request,
            'checkoutSession' => $this->checkoutSession,
            'quoteRepository' => $this->quoteRepository,
            'resultRedirectFactory' => $redirectFactory,
            'abandonedCartData' => $this->abandonedCartData,
            'messageManager' => $this->createMock(ManagerInterface::class),
        ]);
    }

    public function testMalformedTokenIsRefusedWithoutLookup()
    {
        $this->abandonedCartData->method('isValidQuoteToken')->willReturn(false);
        $this->abandonedCartData->expects($this->never())->method('getQuoteId');
        $this->redirect->expects($this->once())->method('setPath')->with('/', $this->anything());

        $this->loadCart->execute();
    }

    public function testUnknownTokenIsRefused()
    {
        $this->abandonedCartData->method('isValidQuoteToken')->willReturn(true);
        $this->abandonedCartData->method('getQuoteId')->with(self::TOKEN)->willReturn(false);
        $this->quoteRepository->expects($this->never())->method('get');
        $this->redirect->expects($this->once())->method('setPath')->with('/', $this->anything());

        $this->loadCart->execute();
    }

    public function testExpiredTokenDoesNotLoadTheCart()
    {
        $this->abandonedCartData->method('isValidQuoteToken')->willReturn(true);
        $this->abandonedCartData->method('getQuoteId')->willReturn('5');
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getIsActive'])->getMock();
        $quote->method('getId')->willReturn(5);
        $quote->method('getIsActive')->willReturn(true);
        $this->quoteRepository->method('get')->with(5)->willReturn($quote);
        $this->abandonedCartData->method('isQuoteTokenExpired')->with($quote)->willReturn(true);
        $this->abandonedCartData->expects($this->never())->method('setQuoteData');
        $this->checkoutSession->expects($this->never())->method('setQuoteId');
        $this->redirect->expects($this->once())->method('setPath')->with('/', $this->anything());

        $this->loadCart->execute();
    }
}
