<?php
declare(strict_types=1);

namespace SkyRoute\Tests\Unit;

use SkyRoute\Services\PasswordPolicy;

final class PasswordPolicyTest extends TestCase
{
    public function testShortPasswordRejected(): void
    {
        $this->assertTrue(count(PasswordPolicy::errors('Ab1')) > 0);
    }

    public function testStrongPasswordAccepted(): void
    {
        $this->assertSame([], PasswordPolicy::errors('Mango-Cloud-7421', ''));
    }

    public function testCommonPasswordRejected(): void
    {
        $this->assertTrue(count(PasswordPolicy::errors('Password123', '')) > 0);
    }

    public function testEmailNameInPasswordRejected(): void
    {
        $errors = PasswordPolicy::errors('Priyasharma-2026x', 'priyasharma@example.com');
        $this->assertTrue(in_array('Password must not contain your email name.', $errors, true));
    }

    public function testHashVerifies(): void
    {
        $hash = PasswordPolicy::hash('Mango-Cloud-7421');
        $this->assertTrue(PasswordPolicy::verify('Mango-Cloud-7421', $hash));
        $this->assertFalse(PasswordPolicy::verify('wrong', $hash));
    }
}
