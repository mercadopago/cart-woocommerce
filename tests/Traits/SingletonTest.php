<?php

namespace MercadoPago\Woocommerce\Tests\Traits;

use MercadoPago\Woocommerce\Traits\Singleton;
use PHPUnit\Framework\TestCase;

class SingletonTest extends TestCase
{
    public function testRepeatedAccessPreservesInstanceState(): void
    {
        $first = SingletonConsumer::instance();
        $first->value = 'retained';

        $this->assertSame($first, SingletonConsumer::instance());
        $this->assertSame('retained', SingletonConsumer::instance()->value);
    }

    public function testInstanceCannotBeCloned(): void
    {
        $this->expectException(\Error::class);

        clone SingletonConsumer::instance();
    }
}

final class SingletonConsumer
{
    use Singleton;

    public string $value = '';
}
