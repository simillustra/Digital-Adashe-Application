<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Auth;

use Adashe\Application\Auth\AuthValidator;
use Adashe\Http\Exception\ApiException;
use PHPUnit\Framework\TestCase;

final class AuthValidatorTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function valid(array $o = []): array
    {
        return array_merge([
            'FullName' => '  Adaobi   Okonkwo ', 'Phone' => '+234 801 234-5678', 'Email' => ' Adaobi@Example.COM ',
            'GovIdType' => 'NIN', 'GovIdNumber' => ' ab-12345 ', 'Password' => 'SecurePass1!', 'PasswordConfirmation' => 'SecurePass1!',
        ], $o);
    }

    /** @return array<string,list<string>> */
    private static function errorsFor(callable $fn): array
    {
        try {
            $fn();
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
            self::assertSame('VALIDATION_ERROR', $e->errorCode);
            return $e->details;
        }
        self::fail('Expected a validation error.');
    }

    public function testNormalisesInput(): void
    {
        $out = AuthValidator::register(self::valid());
        $this->assertSame('Adaobi Okonkwo', $out['FullName']);
        $this->assertSame('+2348012345678', $out['Phone']);
        $this->assertSame('adaobi@example.com', $out['Email']);
        $this->assertSame('AB-12345', $out['GovIdNumber']);
        $this->assertNull($out['NextOfKinName']);
        $this->assertArrayNotHasKey('KycStatus', $out);
    }

    public function testPhoneMustBeInternationalFormat(): void
    {
        foreach (['08012345678', '+0123456789', '+234', '2348012345678', '+2348012345678901234'] as $bad) {
            $this->assertArrayHasKey('Phone', self::errorsFor(fn() => AuthValidator::register(self::valid(['Phone' => $bad]))), $bad);
        }
    }

    public function testGovIdTypeFollowsSchemaPrd(): void
    {
        foreach (['NIN', 'Passport', 'DriversLicense'] as $ok) {
            $this->assertSame($ok, AuthValidator::register(self::valid(['GovIdType' => $ok]))['GovIdType']);
        }
        $this->assertArrayHasKey('GovIdType', self::errorsFor(fn() => AuthValidator::register(self::valid(['GovIdType' => 'nin']))));
    }

    public function testPasswordLengthBounds(): void
    {
        $this->assertArrayHasKey('Password', self::errorsFor(fn() => AuthValidator::register(self::valid(['Password' => '1234567', 'PasswordConfirmation' => '1234567']))));
        $long = str_repeat('a', 129);
        $this->assertArrayHasKey('Password', self::errorsFor(fn() => AuthValidator::register(self::valid(['Password' => $long, 'PasswordConfirmation' => $long]))));
        $this->assertArrayHasKey('Password', self::errorsFor(fn() => AuthValidator::register(self::valid(['Password' => '         ', 'PasswordConfirmation' => '         ']))));
    }

    public function testNonStringValuesAreRejectedNotCoerced(): void
    {
        $errors = self::errorsFor(fn() => AuthValidator::register(self::valid(['Phone' => ['+2348012345678'], 'Password' => 12345678])));
        $this->assertArrayHasKey('Phone', $errors);
        $this->assertArrayHasKey('Password', $errors);
    }

    public function testLoginRefreshForgotResetRequireTheirFields(): void
    {
        $this->assertSame(['Phone', 'Password'], array_keys(self::errorsFor(fn() => AuthValidator::login([]))));
        $this->assertSame(['RefreshToken'], array_keys(self::errorsFor(fn() => AuthValidator::refresh([]))));
        $this->assertSame(['Phone'], array_keys(self::errorsFor(fn() => AuthValidator::forgot([]))));
        $this->assertSame(['Token', 'Password'], array_keys(self::errorsFor(fn() => AuthValidator::reset([]))));
    }
}
