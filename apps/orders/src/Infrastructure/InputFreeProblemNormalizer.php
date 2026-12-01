<?php

declare(strict_types=1);

namespace App\Infrastructure;

use ArrayObject;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * A 422 names the property and the rule, never the rejected input: Symfony puts the value into a violation's
 * parameters ({{ value }}) and the value object's message into the "hint" parameter, and value-object messages may
 * quote the input. Those two are dropped from every violation; the other parameters ({{ limit }}, {{ type }}…) stay.
 */
#[AsDecorator('serializer.normalizer.problem')]
final readonly class InputFreeProblemNormalizer implements NormalizerInterface, SerializerAwareInterface
{
    private const array INPUT_PARAMETERS = ['hint' => true, '{{ value }}' => true];

    public function __construct(
        #[AutowireDecorated]
        private NormalizerInterface $inner,
    ) {
    }

    /**
     * The inner normalizer needs the serializer for the violation list.
     */
    #[Override]
    public function setSerializer(SerializerInterface $serializer): void
    {
        if ($this->inner instanceof SerializerAwareInterface) {
            $this->inner->setSerializer($serializer);
        }
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<array-key, mixed>|string|int|float|bool|ArrayObject<array-key, mixed>|null
     */
    #[Override]
    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|ArrayObject|null
    {
        $problem = $this->inner->normalize($data, $format, $context);
        if (!\is_array($problem) || !\is_array($problem['violations'] ?? null)) {
            return $problem;
        }

        $problem['violations'] = array_map($this->withoutInput(...), $problem['violations']);

        return $problem;
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $this->inner->supportsNormalization($data, $format, $context);
    }

    /**
     * @return array<class-string|'*'|'object'|string, bool|null>
     */
    #[Override]
    public function getSupportedTypes(?string $format): array
    {
        return [FlattenException::class => true];
    }

    private function withoutInput(mixed $violation): mixed
    {
        if (!\is_array($violation)) {
            return $violation;
        }

        unset($violation['hint']);
        if (\is_array($violation['parameters'] ?? null)) {
            $violation['parameters'] = array_diff_key($violation['parameters'], self::INPUT_PARAMETERS);
        }

        return $violation;
    }
}
