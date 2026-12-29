<?php
/**
 * Server-side validation & output sanitization helpers for Team E.
 */
declare(strict_types=1);

final class DistributorValidation
{
    public const ALLOWED_KYC_MIMES = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'pdf'  => 'application/pdf',
    ];

    /**
     * Return expected MIME type if extension is allowed and file bytes match (when file exists).
     */
    public static function verifiedKycMime(string $ext, ?string $tmpPath = null): ?string
    {
        $cleanExt = strtolower(trim($ext));
        if (!isset(self::ALLOWED_KYC_MIMES[$cleanExt])) {
            return null;
        }
        $expected = self::ALLOWED_KYC_MIMES[$cleanExt];
        if ($tmpPath !== null && $tmpPath !== '' && is_file($tmpPath) && class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected = strtolower((string) $finfo->file($tmpPath));
            if ($detected !== $expected) {
                return null;
            }
        }
        return $expected;
    }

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
     * Validate Distributor Aadhaar KYC & Bank/UPI payout details (PAN not required).
     *
     * @return array{valid: bool, data: array<string, mixed>, errors: array<string, string>}
     */
    public static function validateKycAndPayout(array $raw, ?array $aadhaarFile = null): array
    {
        $aadhaar = preg_replace('/\D+/', '', trim((string) ($raw['aadhaar_number'] ?? ''))) ?? '';
        $bankHolder = trim((string) ($raw['bank_account_name'] ?? ''));
        $bankAcc = preg_replace('/\s+/', '', trim((string) ($raw['bank_account_number'] ?? ''))) ?? '';
        $ifsc = strtoupper(trim((string) ($raw['bank_ifsc'] ?? '')));
        $upi = trim((string) ($raw['upi_id'] ?? ''));

        $errors = [];

        if (preg_match('/^[2-9]\d{11}$/', $aadhaar) !== 1) {
            $errors['aadhaar_number'] = 'Enter a valid 12-digit Aadhaar number (PAN Card is not required).';
        }

        if ($aadhaarFile !== null && isset($aadhaarFile['error']) && (int) $aadhaarFile['error'] !== UPLOAD_ERR_NO_FILE) {
            if ((int) $aadhaarFile['error'] !== UPLOAD_ERR_OK) {
                $errors['aadhaar_doc'] = 'Aadhaar document upload failed. Please try again.';
            } else {
                $size = (int) ($aadhaarFile['size'] ?? 0);
                $ext = strtolower(pathinfo((string) ($aadhaarFile['name'] ?? ''), PATHINFO_EXTENSION));
                $tmpPath = isset($aadhaarFile['tmp_name']) ? (string) $aadhaarFile['tmp_name'] : null;
                if ($size <= 0 || $size > 5 * 1024 * 1024) {
                    $errors['aadhaar_doc'] = 'Aadhaar document must be under 5 MB.';
                } elseif (!isset(self::ALLOWED_KYC_MIMES[$ext])) {
                    $errors['aadhaar_doc'] = 'Aadhaar document must be JPG, PNG, or PDF.';
                } elseif (self::verifiedKycMime($ext, $tmpPath) === null) {
                    $errors['aadhaar_doc'] = 'Uploaded file contents do not match its JPG, PNG, or PDF extension.';
                }
            }
        } else {
            $errors['aadhaar_doc'] = 'Upload your Aadhaar Card copy (JPG, PNG, or PDF).';
        }

        $hasBank = $bankHolder !== '' || $bankAcc !== '' || $ifsc !== '';
        $hasUpi = $upi !== '';
        if (!$hasBank && !$hasUpi) {
            $errors['bank_account_number'] = 'Provide Bank Account details or a UPI ID for commission payouts.';
        }

        if ($hasBank) {
            if (mb_strlen($bankHolder) < 3 || mb_strlen($bankHolder) > 120) {
                $errors['bank_account_name'] = 'Enter the bank account holder name (3 to 120 characters).';
            }
            if (preg_match('/^\d{9,18}$/', $bankAcc) !== 1) {
                $errors['bank_account_number'] = 'Bank account number must be 9 to 18 digits.';
            }
            if (preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc) !== 1) {
                $errors['bank_ifsc'] = 'Enter a valid 11-character IFSC code (e.g., SBIN0001234).';
            }
        }

        if ($hasUpi && preg_match('/^[a-zA-Z0-9.\-_]{2,100}@[a-zA-Z]{2,64}$/', $upi) !== 1) {
            $errors['upi_id'] = 'Enter a valid UPI ID (e.g., name@okaxis).';
        }

        return [
            'valid'  => $errors === [],
            'data'   => [
                'aadhaar_number'      => $aadhaar,
                'bank_account_name'   => $bankHolder !== '' ? $bankHolder : null,
                'bank_account_number' => $bankAcc !== '' ? $bankAcc : null,
                'bank_ifsc'           => $ifsc !== '' ? $ifsc : null,
                'upi_id'              => $upi !== '' ? $upi : null,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Validate Direct Authorised Vendor registration submitted by a Distributor.
     *
     * @return array{valid: bool, data: array<string, mixed>, errors: array<string, string>}
     */
    public static function validateVendorRegistration(array $raw): array
    {
        $bizName  = trim((string) ($raw['business_name'] ?? ''));
        $bizCat   = trim((string) ($raw['business_category'] ?? ''));
        $person   = trim((string) ($raw['contact_person'] ?? ''));
        $mobile   = self::normalizeMobile((string) ($raw['contact_number'] ?? ''));
        $altRaw   = trim((string) ($raw['alternate_number'] ?? ''));
        $altMob   = $altRaw !== '' ? self::normalizeMobile($altRaw) : '';
        $email    = strtolower(trim((string) ($raw['email'] ?? '')));
        $address  = trim((string) ($raw['address'] ?? ''));
        $pincode  = trim((string) ($raw['pincode'] ?? ''));
        $terms    = !empty($raw['terms_accepted']);

        $errors = [];

        if (mb_strlen($bizName) < 2 || mb_strlen($bizName) > 200) {
            $errors['business_name'] = 'Enter the Vendor business name (2 to 200 characters).';
        }
        if (mb_strlen($person) < 3 || mb_strlen($person) > 150) {
            $errors['contact_person'] = 'Enter the contact person full name (3 to 150 characters).';
        }
        if (!self::isValidIndianMobile($mobile)) {
            $errors['contact_number'] = 'Enter a valid 10-digit Indian mobile number starting with 6–9.';
        }
        if ($altMob !== '' && !self::isValidIndianMobile($altMob)) {
            $errors['alternate_number'] = 'Alternate contact number must be a valid 10-digit mobile number.';
        }
        if ($email !== '' && (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if (mb_strlen($address) < 10 || mb_strlen($address) > 400) {
            $errors['address'] = 'Enter complete business address (10 to 400 characters).';
        }
        if (!self::isValidPincode($pincode)) {
            $errors['pincode'] = 'Enter a valid 6-digit Indian pincode.';
        }
        if (!$terms) {
            $errors['terms_accepted'] = 'Confirm non-refundable registration terms and accuracy before submitting.';
        }

        return [
            'valid'  => $errors === [],
            'data'   => [
                'business_name'     => $bizName,
                'business_category' => $bizCat !== '' ? $bizCat : null,
                'contact_person'    => $person,
                'contact_number'    => $mobile,
                'alternate_number'  => $altMob !== '' ? $altMob : null,
                'email'             => $email !== '' ? $email : null,
                'address'           => $address,
                'pincode'           => $pincode,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Protect CSV exports against Excel/LibreOffice formula injection (=, +, -, @, tab, CR).
     */
    public static function sanitizeCsvCell(string|int|float|null $value): string
    {
        if (function_exists('sanitize_csv_cell')) {
            return sanitize_csv_cell($value);
        }
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }
        if (is_int($value) || is_float($value) || preg_match('/^-?\d+(?:\.\d+)?$/D', $str) === 1) {
            return $str;
        }
        if (preg_match('/^(?:[\t\r\n\x00-\x1f]|[\s\p{Cf}\x00-\x20]*[=+\-@])/u', $str) === 1) {
            return "'" . $str;
        }
        return $str;
    }
}
