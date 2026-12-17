<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests;

use MonkeysLegion\Session\NativeSerializer;
use PHPUnit\Framework\TestCase;

final class NativeSerializerTest extends TestCase
{
    public function testRestoresOrdinarySessionData(): void
    {
        $serializer = new NativeSerializer();
        $data = ['count' => 3, 'enabled' => false, 'preferences' => ['theme' => 'dark'], 'user' => null];

        $this->assertSame($data, $serializer->restore($serializer->prepare($data)));
        $this->assertSame([], $serializer->restore(''));
        $this->assertSame([], $serializer->restore('not serialized data'));
    }

    public function testDoesNotReconstructStoredObjects(): void
    {
        $serializer = new NativeSerializer();
        $stored = ['value' => (object) ['label' => 'plain data']];

        $restored = $serializer->restore($serializer->prepare($stored));

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $restored['value']);
    }
}
