<?php

namespace Yotpo\SmsBump\Controller\SmsMarketing;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\State\InputMismatchException;
use Magento\Checkout\Model\Session as CheckoutSession;
use Yotpo\SmsBump\Model\Sync\Checkout\Processor as CheckoutProcessor;

/**
 * Class SaveCustomerAttribute - Save customer attribute 'yotpo_accepts_sms_marketing'
 */
class SaveCustomerAttribute implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * Json Factory
     *
     * @var JsonFactory
     */
    protected $jsonResultFactory;

    /**
     * @var RequestInterface
     */
    protected $request;

    /**
     * @var CustomerRepositoryInterface
     */
    protected $customerRepositoryInterface;

    /**
     * @var CheckoutSession
     */
    protected $checkoutSession;

    /**
     * @var CheckoutProcessor
     */
    protected $checkoutProcessor;

    /**
     * @var FormKeyValidator
     */
    private $formKeyValidator;

    /**
     * SaveCustomerAttribute constructor.
     * @param JsonFactory $jsonResultFactory
     * @param RequestInterface $request
     * @param CustomerRepositoryInterface $customerRepositoryInterface
     * @param CheckoutSession $checkoutSession
     * @param CheckoutProcessor $checkoutProcessor
     * @param FormKeyValidator $formKeyValidator
     */
    public function __construct(
        JsonFactory $jsonResultFactory,
        RequestInterface $request,
        CustomerRepositoryInterface $customerRepositoryInterface,
        CheckoutSession $checkoutSession,
        CheckoutProcessor $checkoutProcessor,
        FormKeyValidator $formKeyValidator
    ) {
        $this->jsonResultFactory = $jsonResultFactory;
        $this->request = $request;
        $this->customerRepositoryInterface = $customerRepositoryInterface;
        $this->checkoutSession = $checkoutSession;
        $this->checkoutProcessor = $checkoutProcessor;
        $this->formKeyValidator = $formKeyValidator;
    }

    /**
     * Requires a valid form key on every request, AJAX included.
     *
     * @param RequestInterface $request
     * @return bool
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return $this->formKeyValidator->validate($request);
    }

    /**
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Updates customer attribute
     *
     * @return ResponseInterface|Json|ResultInterface
     * @throws InputException
     * @throws LocalizedException
     * @throws NoSuchEntityException
     * @throws InputMismatchException
     */
    public function execute()
    {
        $acceptsSmsMarketing = $this->request->getParam('acceptsSmsMarketing');
        $checkoutStep = $this->request->getParam('checkoutStep');
        $customerId = $this->checkoutSession->getQuote()->getCustomerId();
        $customerEmail = $this->request->getParam('customerEmail');
        try {
            if ($customerId) {
                $customer = $this->customerRepositoryInterface->getById($customerId);
                $customer->setCustomAttribute(
                    \Yotpo\SmsBump\Model\Config::YOTPO_CUSTOM_ATTRIBUTE_SMS_MARKETING,
                    $acceptsSmsMarketing
                );
                /** @phpstan-ignore-next-line */
                $this->request->setParam('_checkout_in_progress', 1);
                $this->customerRepositoryInterface->save($customer);
            } else {
                $this->checkoutSession->setYotpoSmsMarketing($acceptsSmsMarketing);
                $this->checkoutSession->setYotpoCustomerEmail($customerEmail);
            }
            if ($checkoutStep == 'payment') {
                $this->checkoutProcessor->process($this->checkoutSession->getQuote());
            }
            $status = 'success';
        } catch (InputException | LocalizedException | InputMismatchException | NoSuchEntityException $e) {
            $status = $e->getMessage();
        }
        $result = $this->jsonResultFactory->create();
        return $result->setData(['status' => $status]);
    }
}
