<?php

namespace Yotpo\SmsBump\Test\Unit\Controller\SmsMarketing;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\TestCase;
use Yotpo\SmsBump\Controller\SmsMarketing\SaveCustomerAttribute;

/**
 * Consent changes need POST and a valid form key, AJAX included
 */
class SaveCustomerAttributeTest extends TestCase
{
    public function testAcceptsPostOnly()
    {
        $interfaces = class_implements(SaveCustomerAttribute::class);

        $this->assertArrayHasKey(HttpPostActionInterface::class, $interfaces);
        $this->assertArrayNotHasKey(HttpGetActionInterface::class, $interfaces);
        $this->assertArrayHasKey(CsrfAwareActionInterface::class, $interfaces);
    }

    /**
     * @return array
     */
    public static function formKeyProvider()
    {
        return [
            'valid form key' => [true],
            'missing or wrong form key' => [false],
        ];
    }

    /**
     * @dataProvider formKeyProvider
     * @param bool $formKeyIsValid
     */
    public function testCsrfCheckIsTheFormKeyCheck($formKeyIsValid)
    {
        $request = $this->createMock(RequestInterface::class);
        $formKeyValidator = $this->createMock(FormKeyValidator::class);
        $formKeyValidator->expects($this->once())->method('validate')->with($request)->willReturn($formKeyIsValid);
        $controller = (new ObjectManager($this))->getObject(SaveCustomerAttribute::class, [
            'formKeyValidator' => $formKeyValidator,
        ]);

        $this->assertSame($formKeyIsValid, $controller->validateForCsrf($request));
    }
}
