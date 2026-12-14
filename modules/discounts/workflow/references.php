<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ReferenceGenerationFailed extends RuntimeException {}

/**
 * Provisional public formats. Only a successful unique database insert issues a reference.
 * Configure these values on the server. Never take them from the form.
 */
final readonly class DiscountReferences
{
    private array $purchasePrefixes;
    private array $submissionPrefixes;

    /**
     * @param list<string> $historicalPurchasePrefixes Additional previously issued formats.
     * @param list<string> $historicalSubmissionPrefixes Additional previously issued formats.
     */
    public function __construct(
        private string $purchasePrefix = 'PUR',
        private string $submissionPrefix = 'SUB',
        public int $maxAttempts = 3,
        array $historicalPurchasePrefixes = [],
        array $historicalSubmissionPrefixes = [],
    ) {
        if (!array_is_list($historicalPurchasePrefixes) || !array_is_list($historicalSubmissionPrefixes)) {
            throw new InvalidArgumentException('Expected prefix lists.');
        }
        $this->purchasePrefixes = [$purchasePrefix, 'PUR', ...$historicalPurchasePrefixes];
        $this->submissionPrefixes = [$submissionPrefix, 'SUB', ...$historicalSubmissionPrefixes];
        // VARCHAR(100) leaves 67 characters before the hyphen and 32 hex digits.
        foreach ([...$this->purchasePrefixes, ...$this->submissionPrefixes] as $prefix) {
            if (!is_string($prefix) || preg_match('/\A[A-Z][A-Z0-9]{0,66}\z/', $prefix) !== 1) {
                throw new InvalidArgumentException('Invalid reference prefix.');
            }
        }
        if (array_intersect($this->purchasePrefixes, $this->submissionPrefixes) || $maxAttempts < 1 || $maxAttempts > 5) {
            throw new InvalidArgumentException('Invalid reference configuration.');
        }
    }

    public function purchase(): string
    {
        return $this->purchasePrefix . '-' . self::randomHex(16);
    }

    public function submission(): string
    {
        return $this->submissionPrefix . '-' . self::randomHex(16);
    }

    /** Private retry token issued once per intended entry, separate from the session CSRF token. */
    public function formToken(): string
    {
        return self::randomHex(32);
    }

    public function acceptsPurchase(string $value): bool
    {
        return self::acceptsReference($value, $this->purchasePrefixes);
    }

    public function acceptsSubmission(string $value): bool
    {
        return self::acceptsReference($value, $this->submissionPrefixes);
    }

    private static function acceptsReference(string $value, array $prefixes): bool
    {
        return preg_match('/\A([A-Z][A-Z0-9]{0,66})-[0-9a-f]{32}\z/', $value, $parts) === 1
            && in_array($parts[1], $prefixes, true);
    }

    public function acceptsFormToken(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private static function randomHex(int $length): string
    {
        try {
            $bytes = random_bytes($length);
            if (strlen($bytes) === $length) {
                return bin2hex($bytes);
            }
        } catch (Throwable) {
            // Never fall back to predictable data or leak details from the entropy source.
        }
        throw new ReferenceGenerationFailed('Secure identifier generation is unavailable.');
    }
}
