<?php
declare(strict_types=1);

namespace SkyRoute\Tests\Unit;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Validator;

final class ValidatorTest extends TestCase
{
    public function testTextLengthBounds(): void
    {
        $v = new Validator(['name' => 'A']);
        $v->text('name', 2, 10);
        $this->assertTrue(isset($v->errors()['name']), 'too short should fail');

        $v = new Validator(['name' => 'Asha']);
        $v->text('name', 2, 10);
        $this->assertTrue($v->passes());
    }

    public function testEmailValidation(): void
    {
        $ok = new Validator(['email' => ' Asha@Example.com ']);
        $this->assertSame('asha@example.com', $ok->email('email'));
        $this->assertTrue($ok->passes());

        $bad = new Validator(['email' => 'not-an-email']);
        $bad->email('email');
        $this->assertFalse($bad->passes());
    }

    public function testDateRejectsImpossibleDates(): void
    {
        $v = new Validator(['d' => '2026-02-30']);
        $this->assertSame(null, $v->date('d'));
        $this->assertFalse($v->passes());
    }

    public function testChoiceRejectsUnknownValues(): void
    {
        $v = new Validator(['cabin' => 'couch']);
        $this->assertSame('economy', $v->choice('cabin', ['economy', 'business'], 'economy'));
        $this->assertFalse($v->passes());
    }

    public function testValidateThrowsWithFieldDetails(): void
    {
        $v = new Validator([]);
        $v->text('name', 2, 10);
        $this->assertThrows(HttpException::class, fn () => $v->validate());
    }
}
