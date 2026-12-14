<?php
declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\I18n;
use App\Http\SettingsController;
use PHPUnit\Framework\TestCase;

final class I18nTest extends TestCase
{
    protected function tearDown(): void
    {
        I18n::set(null);
    }

    public function testGermanIsDefaultAndUnchanged(): void
    {
        I18n::set('de');
        self::assertSame('Anmelden', I18n::t('Anmelden'));
        self::assertSame('Benutzername oder Passwort ist falsch.', tr('Benutzername oder Passwort ist falsch.'));
    }

    public function testEnglishTranslatesKnownAndKeepsUnknown(): void
    {
        I18n::set('en');
        self::assertSame('Sign in', I18n::t('Anmelden'));
        self::assertSame('Username or password is incorrect.', tr('Benutzername oder Passwort ist falsch.'));
        self::assertSame('Irgendein Text', I18n::t('Irgendein Text'));
    }

    public function testLanguageSettingAcceptsOnlyKnownValues(): void
    {
        $rule = SettingsController::settingRules()['language'];
        self::assertSame('en', $rule('en'));
        self::assertSame('de', $rule('de'));
        self::assertSame('de', $rule('fr'));
        self::assertSame('de', $rule(''));
    }
}
