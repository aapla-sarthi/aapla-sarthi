<?php
/**
 * Server-side validation & output sanitization helpers for Team E.
 */
declare(strict_types=1);

final class DistributorValidation
{
    /**
     * Normalize mobile string to digits only (stripping spaces/dashes/+91 prefix if 12 digits).
     */
    public static function normalizeMobile(string $input): string
    {
        $digits = preg_replace('/\D+/', '', trim($input)) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        return $digits;
    }

    public static function isValidIndianMobile(string $digits): bool
    {
        return preg_match('/^[6-9]\d{9}$/', $digits) === 1;
    }

    public static function isValidPincode(string $input): bool
    {
        return preg_match('/^[1-9]\d{5}$/', trim($input)) === 1;
    }

    /**
     * Validate Distributor Registration payload (§9.A, §15, §26).
     *
     * @return array{valid: bool, data: array<string, mixed>, errors: array<string, string>}
     */
    public static function validateRegistration(array $raw): array
    {
        $fullName = trim((string) ($raw['full_name'] ?? ''));
        $mobile   = self::normalizeMobile((string) ($raw['contact_number'] ?? ''));
        $altRaw   = trim((string) ($raw['alt_contact'] ?? ''));
        $altMob   = $altRaw !== '' ? self::normalizeMobile($altRaw) : '';
        $email    = strtolower(trim((string) ($raw['email'] ?? '')));
        $address  = trim((string) ($raw['address'] ?? ''));
        $pincode  = trim((string) ($raw['pincode'] ?? ''));
        $terms    = !empty($raw['terms_accepted']);

        $errors = [];

        if (mb_strlen($fullName) < 3 || mb_strlen($fullName) > 150) {
            $errors['full_name'] = 'Enter your full name (3 to 150 characters).';
        } elseif (!preg_match('/^[\p{L}\p{M}\p{N}\s.,&()\'\/-]+$/u', $fullName)) {
            $errors['full_name'] = 'Full name contains unsupported characters.';
        }

        if (!self::isValidIndianMobile($mobile)) {
            $errors['contact_number'] = 'Enter a valid 10-digit Indian mobile number starting with 6–9.';
        }

        if ($altMob !== '' && !self::isValidIndianMobile($altMob)) {
            $errors['alt_contact'] = 'Alternate contact number must be a valid 10-digit mobile number.';
        } elseif ($altMob !== '' && $altMob === $mobile) {
            $errors['alt_contact'] = 'Alternate contact number should differ from primary contact number.';
        }

        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter a valid email address (required for account activation & alerts).';
        }

        if (mb_strlen($address) < 10 || mb_strlen($address) > 400) {
            $errors['address'] = 'Enter your complete address (10 to 400 characters).';
        }

        if (!self::isValidPincode($pincode)) {
            $errors['pincode'] = 'Enter a valid 6-digit Indian pincode.';
        }

        if (!$terms) {
            $errors['terms_accepted'] = 'You must consent to the privacy terms and conditions to submit.';
        }

        return [
            'valid'  => $errors === [],
            'data'   => [
                'full_name'      => $fullName,
                'contact_number' => $mobile,
                'alt_contact'    => $altMob !== '' ? $altMob : null,
                'email'          => $email,
                'address'        => $address,
                'pincode'        => $pincode,
                'terms_accepted' => $terms ? 1 : 0,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Validate password strength for distributor activation/reset (§18).
     */
    public static function validatePassword(string $password, string $confirm): ?string
    {
        if (strlen($password) < 8 || strlen($password) > 128) {
            return 'Password must be between 8 and 128 characters.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Password must include at least one letter and one number.';
        }
        if ($password !== $confirm) {
            return 'Passwords do not match.';
        }
        return null;
    }

    /**
     * Protect CSV exports against Excel/LibreOffice formula injection (=, +, -, @, tab, CR).
     */
    public static function sanitizeCsvCell(string|int|float|null $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str) === 1) {
            return "'" . $str;
        }
        return $str;
    }
}
