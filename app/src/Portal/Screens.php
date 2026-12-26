<?php
declare(strict_types=1);

namespace App\Portal;

use App\Support\Html;

use function App\I18n\h;

final class Screens
{
    private const ICON_MAIL = '<svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="m4 7 8 6 8-6"/></svg>';
    private const ICON_PANEL = '<svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3 5 6v5c0 4.4 3 8.3 7 9.5 4-1.2 7-5.1 7-9.5V6l-7-3Z"/><path d="m9 12 2 2 4-4"/></svg>';

    private static function profile(string $email, string $link): string
    {
        $e = Html::e($email);
        $i = Html::e(mb_strtoupper(mb_substr($email, 0, 1)));
        return <<<HTML
            <div class="user-profile">
                <div class="avatar" aria-hidden="true">{$i}</div>
                <div class="user-info">
                    <div class="email">{$e}</div>
                    <button type="button" class="link-btn change-user" data-action="back">{$link}</button>
                </div>
            </div>
        HTML;
    }

    public static function password(string $email, string $forgot): string
    {
        $e       = Html::e($email);
        $profile = self::profile($email, h('portal.change_user'));
        $eye     = PortalUi::eye('inpPassword');
        $help    = $forgot === '' ? '' : '<details class="forgot"><summary>' . h('portal.forgot') . '</summary><p>' . nl2br(Html::e($forgot)) . '</p></details>';
        $L = [
            'pass' => h('portal.password'), 'ph' => h('portal.password_ph'),
            'submit' => h('portal.login_submit'), 'back' => h('portal.back'),
        ];

        return <<<HTML
        <div class="step-body">
        {$profile}
            <form data-form="login" method="post" novalidate>
                <input type="hidden" name="ajax_action" value="perform_login">
                <input type="text" name="username" value="{$e}" autocomplete="username" hidden readonly tabindex="-1">
                <label for="inpPassword">{$L['pass']}</label>
                <div class="pwd-field">
                    <input type="password" id="inpPassword" name="password" required
                           placeholder="{$L['ph']}" autocomplete="current-password" aria-describedby="loginHint">
                    {$eye}
                </div>
                <div id="loginHint" class="field-hint" aria-live="polite"></div>
                <button type="submit" class="btn-action">{$L['submit']}</button>
            </form>
            {$help}
            <button type="button" class="link-btn back-link" data-action="back">{$L['back']}</button>
        </div>
        HTML;
    }

    public static function code(string $email): string
    {
        $profile = self::profile($email, h('portal.choice.logout_change'));
        $L = [
            'label' => h('portal.code.label'), 'lead' => h('portal.code.lead'), 'help' => h('portal.code.help'),
            'submit' => h('portal.code.submit'), 'back' => h('portal.back'),
        ];

        return <<<HTML
        <div class="step-body">
        {$profile}
            <p class="muted">{$L['lead']}</p>
            <form data-form="code" method="post" novalidate>
                <input type="hidden" name="ajax_action" value="verify_code">
                <label for="inpCode">{$L['label']}</label>
                <input type="text" id="inpCode" name="code" required class="code-input" inputmode="numeric" maxlength="12"
                       autocomplete="one-time-code" autocapitalize="characters" autocorrect="off" spellcheck="false" aria-describedby="codeHint codeHelp">
                <div id="codeHint" class="field-hint" aria-live="polite"></div>
                <button type="submit" class="btn-action">{$L['submit']}</button>
                <p class="muted small" id="codeHelp">{$L['help']}</p>
            </form>
            <button type="button" class="link-btn back-link" data-action="back">{$L['back']}</button>
        </div>
        HTML;
    }

    public static function choice(string $email, string $preferred, bool $webmail, bool $remembered = false): string
    {
        $profile  = self::profile($email, h('portal.choice.logout_change'));
        $mail     = self::ICON_MAIL;
        $panel    = self::ICON_PANEL;
        $preferred = $webmail && $preferred === 'webmail' ? 'webmail' : 'admin';
        $badge    = '<span class="service-last">' . h('portal.choice.last') . '</span>';
        $lastW    = $remembered && $preferred === 'webmail' ? $badge : '';
        $lastA    = $remembered && $preferred === 'admin' ? $badge : '';
        $disW     = $webmail ? '' : ' disabled aria-describedby="choiceNote"';
        $note     = $webmail ? '' : '<p class="choice-note" id="choiceNote">'
            . h('portal.choice.no_mailbox', ['email' => $email, 'link' => \App\I18n\t('portal.choice.logout_change')]) . '</p>';
        $L = [
            'lead' => h('portal.choice.lead'),
            'wName' => h('portal.choice.webmail'), 'wDesc' => h('portal.choice.webmail_desc'),
            'aName' => h('portal.choice.admin'), 'aDesc' => h('portal.choice.admin_desc'),
        ];

        return <<<HTML
        <div class="step-body">
        {$profile}
            <p class="muted choice-lead" id="choiceLead">{$L['lead']}</p>
            <div class="service-choices" role="group" aria-labelledby="choiceLead">
                <button type="button" class="service-card" id="tileWebmail" data-action="choose" data-target="webmail"{$disW}>
                    <span class="service-icon">{$mail}</span>
                    <span class="service-name">{$L['wName']}</span>
                    <span class="service-desc">{$L['wDesc']}</span>
                    {$lastW}
                </button>
                <button type="button" class="service-card" id="tileAdmin" data-action="choose" data-target="admin">
                    <span class="service-icon">{$panel}</span>
                    <span class="service-name">{$L['aName']}</span>
                    <span class="service-desc">{$L['aDesc']}</span>
                    {$lastA}
                </button>
            </div>
            {$note}
            <div id="choiceHint" class="field-hint" aria-live="polite"></div>
            <div id="choiceLive" class="sr-only" aria-live="polite"></div>
        </div>
        HTML;
    }

    public static function choiceFocus(string $preferred, bool $webmail): string
    {
        return $webmail && $preferred === 'webmail' ? 'tileWebmail' : 'tileAdmin';
    }
}
