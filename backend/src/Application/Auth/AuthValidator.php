<?php
declare(strict_types=1);

namespace Adashe\Application\Auth;

use Adashe\Http\Exception\ApiException;

/**
 * Input rules for the auth endpoints. Field names are the PRD's PascalCase JSON fields.
 * Normalisation (documented in PHASE2_NOTES.md):
 *   Phone       — spaces, dashes, dots and brackets removed; must then be E.164 (+ and 8–15 digits)
 *   Email       — trimmed, lower-cased
 *   GovIdNumber — trimmed, upper-cased
 * Unknown fields (e.g. KycStatus, AccountStatus) are ignored — never mass-assigned.
 */
final class AuthValidator
{
    public const GOV_ID_TYPES = ['NIN', 'Passport', 'DriversLicense'];   // Schema PRD personal_identity.GovIdType
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX = 128;

    /** @var array<string,list<string>> */
    private array $errors = [];

    /** @param array<string,mixed> $in */
    private function __construct(private readonly array $in)
    {
    }

    /**
     * @param array<string,mixed> $in
     * @return array{FullName:string,Phone:string,Email:?string,GovIdType:string,GovIdNumber:string,Password:string,NextOfKinName:?string,NextOfKinPhone:?string}
     */
    public static function register(array $in): array
    {
        $v = new self($in);
        $out = [
            'FullName' => $v->name('FullName', true),
            'Phone' => $v->phone('Phone', true),
            'Email' => $v->email('Email'),
            'GovIdType' => $v->enum('GovIdType', self::GOV_ID_TYPES),
            'GovIdNumber' => $v->govIdNumber('GovIdNumber'),
            'Password' => $v->newPassword('Password', 'PasswordConfirmation'),
            'NextOfKinName' => $v->name('NextOfKinName', false),
            'NextOfKinPhone' => $v->phone('NextOfKinPhone', false),
        ];
        $v->throwIfErrors();
        return $out;   // @phpstan-ignore-line — non-null guaranteed once no errors
    }

    /** @param array<string,mixed> $in @return array{Phone:string,Password:string} */
    public static function login(array $in): array
    {
        $v = new self($in);
        $out = ['Phone' => $v->phone('Phone', true), 'Password' => $v->presentString('Password', self::PASSWORD_MAX)];
        $v->throwIfErrors();
        return $out;
    }

    /** @param array<string,mixed> $in */
    public static function refresh(array $in): string
    {
        $v = new self($in);
        $token = $v->presentString('RefreshToken', 256);
        $v->throwIfErrors();
        return (string) $token;
    }

    /** @param array<string,mixed> $in */
    public static function forgot(array $in): string
    {
        $v = new self($in);
        $phone = $v->phone('Phone', true);
        $v->throwIfErrors();
        return (string) $phone;
    }

    /** @param array<string,mixed> $in @return array{Token:string,Password:string} */
    public static function reset(array $in): array
    {
        $v = new self($in);
        $out = ['Token' => $v->presentString('Token', 256), 'Password' => $v->newPassword('Password', 'PasswordConfirmation')];
        $v->throwIfErrors();
        return $out;
    }

    /**
     * PATCH /me (Phase 7) — partial update: only the keys present are validated and returned.
     * Editable per Web PRD §7.9: Email, next of kin, bank details. FullName, Phone and GovId are read-only
     * (unknown keys are ignored, never mass-assigned). Bank details are one set: BankName, BankAccountNumber
     * and BankAccountName are sent together (all three, or all three null to clear them).
     * An empty string or null clears an optional field.
     * @param array<string,mixed> $in
     * @return array<string,?string>
     */
    public static function profile(array $in): array
    {
        $v = new self($in);
        $out = [];
        if (array_key_exists('Email', $in)) {
            $out['Email'] = $v->email('Email');
        }
        foreach (['NextOfKinName' => fn() => $v->name('NextOfKinName', false),
                  'NextOfKinPhone' => fn() => $v->phone('NextOfKinPhone', false),
                  'NextOfKinRelation' => fn() => $v->text('NextOfKinRelation', 2, 50)] as $field => $rule) {
            if (array_key_exists($field, $in)) {
                $out[$field] = $rule();
            }
        }
        $bank = ['BankName', 'BankAccountNumber', 'BankAccountName'];
        $sent = array_values(array_filter($bank, fn(string $f) => array_key_exists($f, $in)));
        if ($sent !== []) {
            $values = [
                'BankName' => $v->text('BankName', 2, 100),
                'BankAccountNumber' => $v->accountNumber('BankAccountNumber'),
                'BankAccountName' => $v->name('BankAccountName', false),
            ];
            $filled = array_filter($values, fn(?string $x) => $x !== null);
            if (count($sent) !== 3 || ($filled !== [] && count($filled) !== 3)) {
                foreach ($bank as $f) {
                    if (!isset($values[$f]) && !isset($v->errors[$f])) {
                        $v->errors[$f][] = 'Bank details must be sent together: BankName, BankAccountNumber and BankAccountName.';
                    }
                }
            }
            $out += $values;
        }
        if ($out === [] && $v->errors === []) {
            $v->errors['_'] = ['Send at least one editable field: Email, NextOfKinName, NextOfKinPhone, NextOfKinRelation, BankName, BankAccountNumber, BankAccountName.'];
        }
        $v->throwIfErrors();
        return $out;
    }

    /**
     * POST /me/password (Phase 7) — same password policy as register / reset.
     * @param array<string,mixed> $in
     * @return array{CurrentPassword:string,Password:string}
     */
    public static function changePassword(array $in): array
    {
        $v = new self($in);
        $current = $v->presentString('CurrentPassword', self::PASSWORD_MAX);
        $new = $v->newPassword('Password', 'PasswordConfirmation');
        if ($current !== null && $new !== null && hash_equals($current, $new)) {
            $v->errors['Password'][] = 'The new password must be different from the current one.';
        }
        $v->throwIfErrors();
        return ['CurrentPassword' => (string) $current, 'Password' => (string) $new];
    }

    /** Normalise a phone for lookups (same rule as validation). */
    public static function normalisePhone(string $raw): string
    {
        return (string) preg_replace('/[\s\-().]/', '', trim($raw));
    }

    // ------------------------------------------------------------------ rules

    private function str(string $field): ?string
    {
        if (!array_key_exists($field, $this->in) || $this->in[$field] === null) {
            return null;
        }
        if (!is_string($this->in[$field])) {
            $this->errors[$field][] = "The $field must be a string.";
            return null;
        }
        return $this->in[$field];
    }

    private function presentString(string $field, int $max): ?string
    {
        $s = $this->str($field);
        if ($s === null || $s === '') {
            $this->errors[$field] ??= ["The $field field is required."];
            return null;
        }
        if (strlen($s) > $max) {
            $this->errors[$field][] = "The $field may not be greater than $max characters.";
            return null;
        }
        return $s;
    }

    private function name(string $field, bool $required): ?string
    {
        $s = $this->str($field);
        $s = $s === null ? null : trim((string) preg_replace('/\s+/u', ' ', $s));
        if ($s === null || $s === '') {
            if ($required) {
                $this->errors[$field] ??= ["The $field field is required."];
            }
            return null;
        }
        if (preg_match('/[\p{Cc}<>]/u', $s) || mb_strlen($s) < 2 || mb_strlen($s) > 150) {
            $this->errors[$field][] = "The $field must be 2–150 characters without control characters or < >.";
            return null;
        }
        return $s;
    }

    private function phone(string $field, bool $required): ?string
    {
        $s = $this->str($field);
        if ($s === null || trim($s) === '') {
            if ($required) {
                $this->errors[$field] ??= ["The $field field is required."];
            }
            return null;
        }
        $n = self::normalisePhone($s);
        if (!preg_match('/^\+[1-9]\d{7,14}$/', $n)) {
            $this->errors[$field][] = "The $field must be in international format, e.g. +2348012345678.";
            return null;
        }
        return $n;
    }

    private function email(string $field): ?string
    {
        $s = $this->str($field);
        $s = $s === null ? null : strtolower(trim($s));
        if ($s === null || $s === '') {
            return null;
        }
        if (strlen($s) > 150 || filter_var($s, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$field][] = "The $field must be a valid email address.";
            return null;
        }
        return $s;
    }

    /** @param list<string> $allowed */
    private function enum(string $field, array $allowed): ?string
    {
        $s = $this->str($field);
        if ($s === null || $s === '') {
            $this->errors[$field] ??= ["The $field field is required."];
            return null;
        }
        if (!in_array($s, $allowed, true)) {
            $this->errors[$field][] = "The $field must be one of: " . implode(', ', $allowed) . '.';
            return null;
        }
        return $s;
    }

    /** Optional free text without control characters or < > (null / '' = not given). */
    private function text(string $field, int $min, int $max): ?string
    {
        $s = $this->str($field);
        $s = $s === null ? null : trim((string) preg_replace('/\s+/u', ' ', $s));
        if ($s === null || $s === '') {
            return null;
        }
        if (preg_match('/[\p{Cc}<>]/u', $s) || mb_strlen($s) < $min || mb_strlen($s) > $max) {
            $this->errors[$field][] = "The $field must be $min–$max characters without control characters or < >.";
            return null;
        }
        return $s;
    }

    /** Bank account number: digits only, 6–20 (column is VARCHAR(20); no bank-specific format is in the PRDs). */
    private function accountNumber(string $field): ?string
    {
        $s = $this->str($field);
        $s = $s === null ? null : (string) preg_replace('/\s+/', '', $s);
        if ($s === null || $s === '') {
            return null;
        }
        if (!preg_match('/^\d{6,20}$/', $s)) {
            $this->errors[$field][] = "The $field must be 6–20 digits.";
            return null;
        }
        return $s;
    }

    private function govIdNumber(string $field): ?string
    {
        $s = $this->str($field);
        $s = $s === null ? null : strtoupper(trim($s));
        if ($s === null || $s === '') {
            $this->errors[$field] ??= ["The $field field is required."];
            return null;
        }
        if (!preg_match('/^[A-Z0-9-]{5,50}$/', $s)) {
            $this->errors[$field][] = "The $field must be 5–50 letters, digits or dashes.";
            return null;
        }
        return $s;
    }

    private function newPassword(string $field, string $confirmField): ?string
    {
        $p = $this->str($field);
        $c = $this->str($confirmField);
        if ($p === null || $p === '') {
            $this->errors[$field] ??= ["The $field field is required."];
            return null;
        }
        $len = mb_strlen($p);
        if ($len < self::PASSWORD_MIN || $len > self::PASSWORD_MAX) {
            $this->errors[$field][] = sprintf('The %s must be %d–%d characters.', $field, self::PASSWORD_MIN, self::PASSWORD_MAX);
            return null;
        }
        if (trim($p) === '') {
            $this->errors[$field][] = "The $field may not be only whitespace.";
            return null;
        }
        if ($c === null || !hash_equals($p, $c)) {
            $this->errors[$confirmField][] = "The $confirmField does not match.";
            return null;
        }
        return $p;
    }

    private function throwIfErrors(): void
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
    }
}
