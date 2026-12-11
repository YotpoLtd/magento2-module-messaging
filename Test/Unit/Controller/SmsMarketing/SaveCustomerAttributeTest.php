<?php

namespace Yotpo\SmsBump\Test\Unit\Controller\SmsMarketing;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use PHPUnit\Framework\TestCase;
use Yotpo\SmsBump\Controller\SmsMarketing\SaveCustomerAttribute;

/**
 * Consent changes must not be reachable by GET, so Magento's form key check applies
 */
class SaveCustomerAttributeTest extends TestCase
{
    public function testAcceptsPostOnly()
    {
        $interfaces = class_implements(SaveCustomerAttribute::class);

        $this->assertArrayHasKey(HttpPostActionInterface::class, $interfaces);
        $this->assertArrayNotHasKey(HttpGetActionInterface::class, $interfaces);
    }
}
