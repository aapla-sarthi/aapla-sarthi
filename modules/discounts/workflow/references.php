<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ReferenceGenerationFailed extends RuntimeException {}

/**
 * Public lookup references. Only a successful unique database insert issues a reference.
 * Legacy prefixes are configured on the server for reading existing records.
 */
final readonly class DiscountReferences
{
    private const PURCHASE_PREFIX = 'P';
    private const SUBMISSION_PREFIX = 'S';
    private const DIGITS = '23456789';
    private const SUFFIX_CHARACTERS = self::DIGITS . 'ABCDEFGHJKMNPQRSTUVWXYZ';

    private array $purchasePrefixes;
    private array $submissionPrefixes;

    /**
     * @param list<string> $historicalPurchasePrefixes Additional previously issued formats.
     * @param list<string> $historicalSubmissionPrefixes Additional previously issued formats.
     */
    public function __construct(
        string $purchasePrefix = 'PUR',
        string $submissionPrefix = 'SUB',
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
        return self::randomReference(self::PURCHASE_PREFIX);
    }

    public function submission(): string
    {
        return self::randomReference(self::SUBMISSION_PREFIX);
    }

    /** Private retry token issued once per intended entry, separate from the session CSRF token. */
    public function formToken(): string
    {
        return self::randomHex(32);
    }

    public function acceptsPurchase(string $value): bool
    {
        return self::acceptsShortReference($value, self::PURCHASE_PREFIX)
            || preg_match('/\A[1-3][0-9]{5}\z/', $value) === 1
            || preg_match('/\APUR-[0-9]{8}-[0-9A-F]{8}\z/', $value) === 1
            || self::acceptsLegacyReference($value, $this->purchasePrefixes);
    }

    public function acceptsSubmission(string $value): bool
    {
        return self::acceptsShortReference($value, self::SUBMISSION_PREFIX)
            || preg_match('/\A[4-9][0-9]{5}\z/', $value) === 1
            || preg_match('/\ADSC-[0-9]{8}-[0-9A-F]{8}\z/', $value) === 1
            || self::acceptsLegacyReference($value, $this->submissionPrefixes);
    }

    private static function acceptsShortReference(string $value, string $prefix): bool
    {
        return preg_match('/\A' . $prefix . '[' . self::DIGITS . '][' . self::SUFFIX_CHARACTERS . ']{4}\z/', $value) === 1;
    }

    private static function acceptsLegacyReference(string $value, array $prefixes): bool
    {
        return preg_match('/\A([A-Z][A-Z0-9]{0,66})-[0-9a-f]{32}\z/', $value, $parts) === 1
            && in_array($parts[1], $prefixes, true);
    }

    public function acceptsFormToken(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private static function randomReference(string $prefix): string
    {
        try {
            $reference = $prefix . self::DIGITS[random_int(0, strlen(self::DIGITS) - 1)];
            for ($index = 0; $index < 4; $index++) {
                $reference .= self::SUFFIX_CHARACTERS[random_int(0, strlen(self::SUFFIX_CHARACTERS) - 1)];
            }
            return $reference;
        } catch (Throwable) {
            throw new ReferenceGenerationFailed('Secure identifier generation is unavailable.');
        }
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
