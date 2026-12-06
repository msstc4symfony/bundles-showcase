<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The application's serializer reads and writes a PostalAddress through the vo-postal codec of codec_providers: the
 * composite has no string form, so without the codec the bundle's normalizer cannot handle it.
 */
final class PostalAddressSerializerTest extends KernelTestCase
{
    public function testThePostalAddressRoundTripsThroughTheCodec(): void
    {
        $serializer = self::getContainer()->get('serializer');
        self::assertInstanceOf(NormalizerInterface::class, $serializer);
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);
        $address = PostalAddress::of(CountryCode::DE, 'Musterstadt', ['Musterstraße 1'], '12345');

        $payload = $serializer->normalize($address);

        self::assertSame(
            ['country' => 'DE', 'postalCode' => '12345', 'locality' => 'Musterstadt', 'line1' => 'Musterstraße 1', 'line2' => null, 'line3' => null, 'line4' => null, 'dependentLocality' => null, 'administrativeArea' => null],
            $payload,
        );
        $restored = $serializer->denormalize($payload, PostalAddress::class);
        self::assertInstanceOf(PostalAddress::class, $restored);
        self::assertTrue($restored->equals($address));
    }
}
