<?php
if (!defined('ABSPATH')) exit; // Exit if accessed directly

/**
 * "WSMS v8 is ready" on WSMS's own screens. Three faces: ready (with the readiness check),
 * a v7 Pro or add-on customer, and a site that cannot run v8 yet. Plus the confirm window.
 *
 * Its classes avoid `notice`, which the WSMS dashboard hides.
 *
 * @var array $v8 Built by WP_SMS\Admin\V8Bridge\V8Bridge::renderNotice().
 */

$wsmsV8Tick  = '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 8.5l3 3 7-7" stroke="#00a32a" stroke-width="2" fill="none"/></svg>';
$wsmsV8Cross = '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4 4l8 8M12 4l-8 8" stroke="#d63638" stroke-width="2" fill="none"/></svg>';
$wsmsV8Info  = '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><circle cx="8" cy="8" r="6" stroke="#996800" stroke-width="1.6" fill="none"/><path d="M8 5v3.5M8 10.5v.5" stroke="#996800" stroke-width="1.6"/></svg>';
$wsmsV8Svg   = [
    'svg'    => ['width' => true, 'height' => true, 'viewbox' => true, 'aria-hidden' => true, 'focusable' => true],
    'path'   => ['d' => true, 'stroke' => true, 'stroke-width' => true, 'fill' => true],
    'circle' => ['cx' => true, 'cy' => true, 'r' => true, 'stroke' => true, 'stroke-width' => true, 'fill' => true],
];
$wsmsV8Label = $v8['label'];
?>
<style>
    .wsms-v8, .wsms-v8-dialog { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif; color: #1d2327; box-sizing: border-box; }
    .wsms-v8 *, .wsms-v8-dialog * { box-sizing: border-box; }
    .wsms-v8 { margin: 20px 20px 16px 0; }
    /* WSMS's page moves the notice into its content, above its own notices (V8NoticeSlot.jsx). Until then it waits unseen. */
    .toplevel_page_wsms #wpbody-content > .wsms-v8 { display: none; margin: 20px; }
    .toplevel_page_wsms #wpbody-content > .wsms-v8--stay { display: block; }
    .toplevel_page_wsms .wsms-settings-app .wsms-v8 { margin: 0 0 16px; }
    .wsms-v8 p { margin: 0; }
    .wsms-v8 a, .wsms-v8-dialog a { color: #1d4ed8; }
    .wsms-v8 a:hover, .wsms-v8 a:focus { color: #1e40af; }
    .wsms-v8__card { position: relative; display: flex; gap: 28px; align-items: stretch; background: #eff5ff; border: 1px solid #b6cdf5; border-radius: 8px; padding: 20px 48px 20px 24px; }
    .wsms-v8__card--column { flex-direction: column; gap: 14px; }
    .wsms-v8__main { flex: 1; display: flex; flex-direction: column; gap: 8px; min-width: 0; }
    .wsms-v8__eyebrow { font-size: 12px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #1d4ed8; }
    .wsms-v8__title { font-size: 18px; font-weight: 600; line-height: 1.4; }
    .wsms-v8__text { font-size: 13px; line-height: 1.6; color: #50575e; max-width: 560px; }
    .wsms-v8__actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; padding-top: 8px; }
    .wsms-v8__button { display: inline-flex; align-items: center; justify-content: center; height: 40px; padding: 0 18px; border-radius: 6px; font-size: 14px; font-weight: 600; line-height: 1; cursor: pointer; text-decoration: none; background: #1d4ed8; color: #fff !important; border: 1px solid #1d4ed8; }
    .wsms-v8__button:hover, .wsms-v8__button:focus { background: #1e40af; border-color: #1e40af; color: #fff; }
    .wsms-v8__button:focus { outline: 2px solid #1d4ed8; outline-offset: 2px; box-shadow: none; }
    .wsms-v8__button--secondary { background: #fff; color: #1d4ed8 !important; font-weight: 400; }
    .wsms-v8__button--secondary:hover, .wsms-v8__button--secondary:focus { background: #dbeafe; border-color: #1e40af; color: #1e40af !important; }
    .wsms-v8__button--quiet { background: #fff; color: #1d2327 !important; border-color: #c3c4c7; font-weight: 400; }
    .wsms-v8__button--quiet:hover, .wsms-v8__button--quiet:focus { background: #f6f7f7; border-color: #8c8f94; color: #1d2327 !important; }
    .wsms-v8__button[disabled] { opacity: .7; cursor: wait; }
    .wsms-v8__site { width: 300px; flex-shrink: 0; border-left: 1px solid #c9dbf8; padding-left: 24px; display: flex; flex-direction: column; gap: 10px; justify-content: center; }
    .wsms-v8__site-title { font-size: 12px; font-weight: 600; color: #50575e; }
    .wsms-v8__check { display: flex; gap: 8px; align-items: center; font-size: 13px; line-height: 1.5; }
    .wsms-v8__check svg { flex-shrink: 0; }
    .wsms-v8__hold { font-size: 13px; color: #50575e; }
    .wsms-v8__dismiss { position: absolute; top: 8px; right: 8px; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; color: #787c82 !important; border-radius: 4px; text-decoration: none; }
    .wsms-v8__dismiss:hover, .wsms-v8__dismiss:focus { color: #1d2327 !important; background: #f6f7f7; }
    .wsms-v8__badges { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
    .wsms-v8__badge { font-size: 12px; font-weight: 600; background: #dbeafe; color: #1e40af; border-radius: 99px; padding: 3px 10px; }
    .wsms-v8__badge--ok { background: #edfaef; color: #00691c; }
    .wsms-v8__badge--ended { background: #fcf0d8; color: #7a4b00; }
    .wsms-v8__steps { display: flex; flex-direction: column; gap: 10px; margin: 0; padding: 0; list-style: none; }
    .wsms-v8__steps li { display: flex; gap: 10px; align-items: center; margin: 0; font-size: 13px; line-height: 1.5; }
    .wsms-v8__step-number { width: 24px; height: 24px; border-radius: 99px; background: #1d4ed8; color: #fff; font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .wsms-v8__note { font-size: 13px; color: #50575e; }
    .wsms-v8__plain { position: relative; display: flex; flex-direction: column; gap: 10px; background: #fff; border: 1px solid #c3c4c7; border-left: 4px solid #dba617; box-shadow: 0 1px 1px rgba(0, 0, 0, .04); padding: 14px 48px 14px 14px; }
    .wsms-v8__plain--error { border-left-color: #d63638; }
    .wsms-v8__plain a { color: #2271b1; }
    .wsms-v8__plain .wsms-v8__dismiss { top: 6px; right: 4px; }
    .wsms-v8__plain-title { font-size: 14px; font-weight: 600; }
    .wsms-v8__plain-text { font-size: 13px; line-height: 1.6; max-width: 820px; }
    .wsms-v8__copied { font-size: 13px; color: #00691c; }
    .wsms-v8 + .wsms-v8 { margin-top: 0; }
    .wsms-v8-dialog { width: 520px; max-width: calc(100vw - 32px); border: 0; border-radius: 10px; box-shadow: 0 12px 40px rgba(0, 0, 0, .3); padding: 28px; }
    .wsms-v8-dialog::backdrop { background: rgba(0, 0, 0, .55); }
    .wsms-v8-dialog form { display: flex; flex-direction: column; gap: 16px; margin: 0; }
    .wsms-v8-dialog__title { margin: 0; font-size: 20px; font-weight: 600; line-height: 1.4; }
    .wsms-v8-dialog__list { display: flex; flex-direction: column; gap: 10px; margin: 0; padding: 0; list-style: none; font-size: 14px; line-height: 1.5; }
    .wsms-v8-dialog__list li { display: flex; gap: 10px; margin: 0; }
    .wsms-v8-dialog__list svg { flex-shrink: 0; margin-top: 3px; }
    .wsms-v8-dialog__option { display: flex; gap: 8px; align-items: center; font-size: 13px; color: #50575e; }
    .wsms-v8-dialog__option input[type=checkbox] { -webkit-appearance: checkbox; appearance: auto; accent-color: #1d4ed8; width: 16px; height: 16px; margin: 0; border: 0; box-shadow: none; }
    .wsms-v8-dialog__option input[type=checkbox]::before { content: none; }
    .wsms-v8-dialog__buttons { display: flex; gap: 10px; justify-content: flex-end; padding-top: 8px; }
    @media screen and (max-width: 960px) {
        .wsms-v8__card { flex-wrap: wrap; }
        .wsms-v8__site { width: 100%; border-left: 0; border-top: 1px solid #c9dbf8; padding: 16px 0 0; }
    }
    @media screen and (max-width: 782px) {
        .wsms-v8 { margin: 16px 10px; }
    }
    .rtl .wsms-v8 { margin: 20px 0 16px 20px; }
    .rtl .wsms-v8__card { padding: 20px 24px 20px 48px; }
    .rtl .wsms-v8__site { border-left: 0; border-right: 1px solid #c9dbf8; padding-left: 0; padding-right: 24px; }
    .rtl .wsms-v8__dismiss { right: auto; left: 8px; }
    .rtl .wsms-v8__plain { border-left: 1px solid #c3c4c7; border-right: 4px solid #dba617; padding: 14px 14px 14px 48px; }
    .rtl .wsms-v8__plain--error { border-right-color: #d63638; }
    /* WSMS's own dark look. */
    [data-theme="dark"] .wsms-v8, [data-theme="dark"] .wsms-v8-dialog { color: #f1ede9; }
    [data-theme="dark"] .wsms-v8-dialog { color-scheme: dark; }
    [data-theme="dark"] .wsms-v8__plain, [data-theme="dark"] .wsms-v8-dialog { background: #211e1c; border-color: #4e4742; }
    [data-theme="dark"] .wsms-v8__card { background: #16223a; border-color: #2f4a78; }
    [data-theme="dark"] .wsms-v8__plain { border-left-color: #dba617; }
    [data-theme="dark"] .wsms-v8__plain--error { border-left-color: #d63638; }
    [data-theme="dark"] .rtl .wsms-v8__plain { border-left-color: #4e4742; border-right-color: #dba617; }
    [data-theme="dark"] .rtl .wsms-v8__plain--error { border-left-color: #4e4742; border-right-color: #d63638; }
    [data-theme="dark"] .wsms-v8__plain .button { background: #322d29; border-color: #6b615a; color: #f1ede9; }
    [data-theme="dark"] .wsms-v8__plain .button:hover, [data-theme="dark"] .wsms-v8__plain .button:focus { background: #3f3934; border-color: #8a7f76; color: #f1ede9; }
    [data-theme="dark"] .wsms-v8__site { border-color: #2f4a78; }
    [data-theme="dark"] .wsms-v8__text, [data-theme="dark"] .wsms-v8__site-title, [data-theme="dark"] .wsms-v8__hold, [data-theme="dark"] .wsms-v8__note, [data-theme="dark"] .wsms-v8-dialog__option { color: #c4bbb3; }
    [data-theme="dark"] .wsms-v8__eyebrow, [data-theme="dark"] .wsms-v8 a, [data-theme="dark"] .wsms-v8-dialog a { color: #8ab4ff; }
    [data-theme="dark"] .wsms-v8__badge { background: #1f3b69; color: #cfe0ff; }
    [data-theme="dark"] .wsms-v8__badge--ended { background: #46320f; color: #f5cf87; }
    [data-theme="dark"] .wsms-v8__badge--ok { background: #17361f; color: #8fdc9f; }
    [data-theme="dark"] .wsms-v8__button--secondary, [data-theme="dark"] .wsms-v8__button--quiet { background: transparent; border-color: #6b615a; color: #f1ede9 !important; }
    [data-theme="dark"] .wsms-v8__button--secondary:hover, [data-theme="dark"] .wsms-v8__button--secondary:focus, [data-theme="dark"] .wsms-v8__button--quiet:hover, [data-theme="dark"] .wsms-v8__button--quiet:focus { background: #322d29; border-color: #8a7f76; }
    [data-theme="dark"] .wsms-v8__dismiss { color: #a89e96 !important; }
    [data-theme="dark"] .wsms-v8__dismiss:hover, [data-theme="dark"] .wsms-v8__dismiss:focus { color: #f1ede9 !important; background: #322d29; }
    [data-theme="dark"] .wsms-v8__copied { color: #8fdc9f; }
</style>

<?php if (!empty($v8['error'])) : ?>
    <div class="wsms-v8 wsms-v8--stay" role="alert">
        <div class="wsms-v8__plain wsms-v8__plain--error">
            <p class="wsms-v8__plain-title"><?php esc_html_e('WSMS v8 was not installed', 'wp-sms'); ?></p>
            <p class="wsms-v8__plain-text"><?php echo esc_html($v8['error']); ?></p>
            <p class="wsms-v8__plain-text"><?php esc_html_e('WSMS 7 is still running. You can try again, or update later.', 'wp-sms'); ?></p>
        </div>
    </div>
<?php endif; ?>

<?php if (!empty($v8['release'])) : ?>
    <?php ob_start(); ?>
    <a class="wsms-v8__dismiss" data-wsms-v8-quiet=".wsms-v8" href="<?php echo esc_url($v8['dismissUrl']); ?>">
        <span class="screen-reader-text"><?php esc_html_e('Dismiss this notice.', 'wp-sms'); ?></span>
        <svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4 4l8 8M12 4l-8 8" stroke="currentColor" stroke-width="1.6" fill="none"/></svg>
    </a>
    <?php $wsmsV8Dismiss = ob_get_clean(); ?>

    <?php ob_start(); ?>
    <?php if (!empty($v8['heldUntil'])) : ?>
        <p class="wsms-v8__hold">
            <?php
            /* translators: %s: a date, such as January 28, 2027 */
            echo esc_html(sprintf(__('Automatic update held until %s.', 'wp-sms'), $v8['heldUntil']));
            ?>
            <a data-wsms-v8-quiet=".wsms-v8__hold" href="<?php echo esc_url($v8['allowUrl']); ?>"><?php esc_html_e('Allow now', 'wp-sms'); ?></a>
        </p>
    <?php endif; ?>
    <?php $wsmsV8Hold = ob_get_clean(); ?>

    <?php if ($v8['variant'] === 'cant-run') : ?>
        <div class="wsms-v8">
            <div class="wsms-v8__plain">
                <p class="wsms-v8__plain-title">
                    <?php
                    /* translators: %s: version, such as v8 */
                    echo esc_html(sprintf(__('WSMS %s is out, but this site needs a small change first', 'wp-sms'), $wsmsV8Label));
                    ?>
                </p>
                <p class="wsms-v8__plain-text">
                    <?php
                    if (!$v8['checks']['php']) {
                        esc_html_e('WSMS keeps working as it is now and still gets fixes. To move to v8, ask your host to update one thing:', 'wp-sms');
                    } else {
                        esc_html_e('WSMS keeps working as it is now and still gets fixes. To move to v8, update one thing:', 'wp-sms');
                    }
                    ?>
                </p>
                <div class="wsms-v8__check">
                    <?php
                    echo wp_kses($v8['checks']['php'] ? $wsmsV8Tick : $wsmsV8Cross, $wsmsV8Svg);
                    if ($v8['checks']['php']) {
                        /* translators: %s: PHP version */
                        echo esc_html(sprintf(__('PHP %s is fine.', 'wp-sms'), $v8['php']));
                    } else {
                        /* translators: 1: PHP version on this site, 2: PHP version WSMS v8 needs */
                        echo esc_html(sprintf(__('PHP %1$s on this site. WSMS v8 needs PHP %2$s or newer.', 'wp-sms'), $v8['php'], $v8['minPhp']));
                    }
                    ?>
                </div>
                <div class="wsms-v8__check">
                    <?php
                    echo wp_kses($v8['checks']['wp'] ? $wsmsV8Tick : $wsmsV8Cross, $wsmsV8Svg);
                    if ($v8['checks']['wp']) {
                        /* translators: %s: WordPress version */
                        echo esc_html(sprintf(__('WordPress %s is fine.', 'wp-sms'), $v8['wp']));
                    } else {
                        /* translators: 1: WordPress version on this site, 2: WordPress version WSMS v8 needs */
                        echo esc_html(sprintf(__('WordPress %1$s on this site. WSMS v8 needs WordPress %2$s or newer.', 'wp-sms'), $v8['wp'], $v8['minWp']));
                    }
                    ?>
                </div>
                <div class="wsms-v8__actions">
                    <?php if (!$v8['checks']['php']) : ?>
                        <?php
                        /* translators: 1: site address, 2: PHP version WSMS v8 needs, 3: PHP version on the site */
                        $wsmsV8HostNote = sprintf(__('Hello, could you update PHP on %1$s to version %2$s or newer? The site runs PHP %3$s now, and the WSMS plugin needs the newer version. Thank you.', 'wp-sms'), $v8['siteUrl'], $v8['minPhp'], $v8['php']);
                        ?>
                        <button type="button" class="button" data-wsms-v8-copy="<?php echo esc_attr($wsmsV8HostNote); ?>"><?php esc_html_e('Copy a note for my host', 'wp-sms'); ?></button>
                        <span class="wsms-v8__copied" hidden><?php esc_html_e('Copied.', 'wp-sms'); ?></span>
                        <a href="<?php echo esc_url($v8['updatePhpUrl']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('How to update PHP', 'wp-sms'); ?></a>
                    <?php else : ?>
                        <a class="button" href="<?php echo esc_url($v8['updateWpUrl']); ?>"><?php esc_html_e('Update WordPress', 'wp-sms'); ?></a>
                    <?php endif; ?>
                </div>
                <?php echo $wsmsV8Dismiss; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts ?>
            </div>
        </div>

    <?php elseif ($v8['variant'] === 'pro') : ?>
        <div class="wsms-v8">
            <div class="wsms-v8__card wsms-v8__card--column">
                <div class="wsms-v8__badges">
                    <?php if (!empty($v8['early'])) : ?>
                        <span class="wsms-v8__badge"><?php esc_html_e('Early access', 'wp-sms'); ?></span>
                    <?php endif; ?>
                    <span class="wsms-v8__badge"><?php echo $v8['hasPro'] ? esc_html__('You have WP SMS Pro', 'wp-sms') : esc_html__('You have WP SMS add-ons', 'wp-sms'); ?></span>
                    <?php if ($v8['ended']) : ?>
                        <span class="wsms-v8__badge wsms-v8__badge--ended"><?php esc_html_e('Your license has ended', 'wp-sms'); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($v8['validUntil'])) : ?>
                        <span class="wsms-v8__badge wsms-v8__badge--ok">
                            <?php
                            /* translators: %s: a date, such as March 14, 2027 */
                            echo esc_html($v8['lifetime'] ? __('Lifetime license', 'wp-sms') : sprintf(__('License valid until %s', 'wp-sms'), $v8['validUntil']));
                            ?>
                        </span>
                    <?php endif; ?>
                </div>
                <p class="wsms-v8__title">
                    <?php
                    echo esc_html($v8['hasPro']
                        /* translators: %s: version, such as v8 */
                        ? sprintf(__('Your Pro features work in WSMS %s too.', 'wp-sms'), $wsmsV8Label)
                        /* translators: %s: version, such as v8 */
                        : sprintf(__('Your add-on features work in WSMS %s too.', 'wp-sms'), $wsmsV8Label));
                    ?>
                </p>
                <ol class="wsms-v8__steps">
                    <li><span class="wsms-v8__step-number" aria-hidden="true">1</span><span><?php esc_html_e('Update WSMS to v8.', 'wp-sms'); ?></span></li>
                    <li><span class="wsms-v8__step-number" aria-hidden="true">2</span><span><?php echo $v8['ended'] ? esc_html__('Renew your license, then download WSMS Premium from your account and install it.', 'wp-sms') : esc_html__('Download WSMS Premium from your account and install it.', 'wp-sms'); ?></span></li>
                    <li><span class="wsms-v8__step-number" aria-hidden="true">3</span><span><?php echo !empty($v8['hasSavedKey']) ? esc_html__('Done. It finds your license key by itself.', 'wp-sms') : esc_html__('Sign in to your account or enter your license key on the License page.', 'wp-sms'); ?></span></li>
                </ol>
                <div class="wsms-v8__actions">
                    <button type="button" class="wsms-v8__button" data-wsms-v8-open><?php esc_html_e('Update to v8', 'wp-sms'); ?></button>
                    <a class="wsms-v8__button wsms-v8__button--secondary" href="<?php echo esc_url($v8['premiumUrl']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get WSMS Premium', 'wp-sms'); ?></a>
                    <a href="<?php echo esc_url($v8['whatsNewUrl']); ?>" target="_blank" rel="noopener noreferrer">
                        <?php
                        /* translators: %s: version, such as v8 */
                        echo esc_html(sprintf(__('What\'s new in %s', 'wp-sms'), $wsmsV8Label));
                        ?>
                    </a>
                </div>
                <p class="wsms-v8__note"><?php esc_html_e('These features stop until you install Premium. Nothing is deleted.', 'wp-sms'); ?></p>
                <?php echo $wsmsV8Hold; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts ?>
                <?php echo $wsmsV8Dismiss; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts ?>
            </div>
        </div>

    <?php else : ?>
        <div class="wsms-v8">
            <div class="wsms-v8__card">
                <div class="wsms-v8__main">
                    <p class="wsms-v8__eyebrow"><?php echo $v8['early'] ? esc_html__('Early access', 'wp-sms') : esc_html__('New version', 'wp-sms'); ?></p>
                    <p class="wsms-v8__title">
                        <?php
                        echo esc_html($v8['early']
                            /* translators: %s: version, such as v8 */
                            ? sprintf(__('WSMS %s is ready to try.', 'wp-sms'), $wsmsV8Label)
                            /* translators: %s: version, such as v8 */
                            : sprintf(__('WSMS %s is here.', 'wp-sms'), $wsmsV8Label));
                        ?>
                    </p>
                    <p class="wsms-v8__text"><?php
                        echo $v8['early']
                            ? esc_html__('Your settings, subscribers and messages come with you. Try it now, or wait for the official release.', 'wp-sms')
                            : esc_html__('Your settings, subscribers and messages come with you.', 'wp-sms');
                    ?></p>
                    <div class="wsms-v8__actions">
                        <button type="button" class="wsms-v8__button" data-wsms-v8-open>
                            <?php
                            /* translators: %s: version, such as v8 */
                            echo esc_html(sprintf(__('Try WSMS %s', 'wp-sms'), $wsmsV8Label));
                            ?>
                        </button>
                        <a href="<?php echo esc_url($v8['whatsNewUrl']); ?>" target="_blank" rel="noopener noreferrer">
                            <?php
                            /* translators: %s: version, such as v8 */
                            echo esc_html(sprintf(__('What\'s new in %s', 'wp-sms'), $wsmsV8Label));
                            ?>
                        </a>
                    </div>
                    <?php echo $wsmsV8Hold; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts ?>
                </div>
                <div class="wsms-v8__site">
                    <p class="wsms-v8__site-title"><?php esc_html_e('Your site', 'wp-sms'); ?></p>
                    <div class="wsms-v8__check">
                        <?php echo wp_kses($wsmsV8Tick, $wsmsV8Svg); ?>
                        <?php
                        /* translators: 1: PHP version on this site, 2: PHP version WSMS v8 needs */
                        echo esc_html(sprintf(__('PHP %1$s (needs %2$s or newer)', 'wp-sms'), $v8['php'], $v8['minPhp']));
                        ?>
                    </div>
                    <div class="wsms-v8__check">
                        <?php echo wp_kses($wsmsV8Tick, $wsmsV8Svg); ?>
                        <?php
                        /* translators: 1: WordPress version on this site, 2: WordPress version WSMS v8 needs */
                        echo esc_html(sprintf(__('WordPress %1$s (needs %2$s or newer)', 'wp-sms'), $v8['wp'], $v8['minWp']));
                        ?>
                    </div>
                </div>
                <?php echo $wsmsV8Dismiss; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($v8['variant'] !== 'cant-run') : ?>
        <dialog class="wsms-v8-dialog" id="wsms-v8-confirm" aria-labelledby="wsms-v8-confirm-title">
            <form method="post" action="<?php echo esc_url($v8['postUrl']); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr($v8['action']); ?>">
                <?php wp_nonce_field($v8['action']); ?>
                <p class="wsms-v8-dialog__title" id="wsms-v8-confirm-title">
                    <?php
                    /* translators: %s: version, such as v8 */
                    echo esc_html(sprintf(__('Update to WSMS %s?', 'wp-sms'), $wsmsV8Label));
                    ?>
                </p>
                <ul class="wsms-v8-dialog__list">
                    <li><?php echo wp_kses($wsmsV8Tick, $wsmsV8Svg); ?><span><?php esc_html_e('It takes about a minute.', 'wp-sms'); ?></span></li>
                    <li><?php echo wp_kses($wsmsV8Tick, $wsmsV8Svg); ?><span><?php esc_html_e('Your settings, subscribers and messages come with you.', 'wp-sms'); ?></span></li>
                    <li><?php echo wp_kses($wsmsV8Info, $wsmsV8Svg); ?><span><?php esc_html_e('SMS sending and sign-in codes pause right after the update until you finish the 1-minute migration on the next screen.', 'wp-sms'); ?></span></li>
                    <?php if ($v8['variant'] === 'pro') : ?>
                        <li><?php echo wp_kses($wsmsV8Info, $wsmsV8Svg); ?><span><?php echo $v8['hasPro'] ? esc_html__('Your Pro features wait until you install WSMS Premium from your account. Nothing is deleted.', 'wp-sms') : esc_html__('Your add-on features wait until you install WSMS Premium from your account. Nothing is deleted.', 'wp-sms'); ?></span></li>
                    <?php endif; ?>
                    <?php if (!empty($v8['isMultisite'])) : ?>
                        <li><?php echo wp_kses($wsmsV8Info, $wsmsV8Svg); ?><span><?php esc_html_e('This updates WSMS for every site on this network.', 'wp-sms'); ?></span></li>
                    <?php endif; ?>
                    <li>
                        <?php echo wp_kses($wsmsV8Info, $wsmsV8Svg); ?>
                        <span><?php echo $v8['early'] ? esc_html__('WSMS v8 is still an early version. Back up your site before you update.', 'wp-sms') : esc_html__('Back up your site before you update.', 'wp-sms'); ?></span>
                    </li>
                </ul>
                <?php if (!empty($v8['showAutoUpdateOption'])) : ?>
                    <label class="wsms-v8-dialog__option">
                        <input type="checkbox" name="auto_update" value="1">
                        <?php esc_html_e('Update WSMS automatically from now on', 'wp-sms'); ?>
                    </label>
                <?php endif; ?>
                <div class="wsms-v8-dialog__buttons">
                    <button type="button" class="wsms-v8__button wsms-v8__button--quiet" data-wsms-v8-close><?php esc_html_e('Not now', 'wp-sms'); ?></button>
                    <button type="submit" class="wsms-v8__button" data-wsms-v8-busy="<?php esc_attr_e('Updating…', 'wp-sms'); ?>">
                        <?php
                        /* translators: %s: version, such as v8 */
                        echo esc_html(sprintf(__('Update to %s', 'wp-sms'), $wsmsV8Label));
                        ?>
                    </button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>

    <script>
        (function () {
            var dialog = document.getElementById('wsms-v8-confirm');

            // WSMS's page did not start, so nothing moved the notice: show it where it is.
            setTimeout(function () {
                document.querySelectorAll('#wpbody-content > .wsms-v8').forEach(function (notice) {
                    notice.classList.add('wsms-v8--stay');
                });
            }, 5000);

            // Sent without leaving the page, which may hold settings nobody has saved yet.
            document.querySelectorAll('[data-wsms-v8-quiet]').forEach(function (link) {
                link.addEventListener('click', function (event) {
                    if (!window.fetch || event.metaKey || event.ctrlKey || event.shiftKey) {
                        return;
                    }
                    event.preventDefault();

                    var done = link.closest(link.getAttribute('data-wsms-v8-quiet'));
                    done.style.opacity = '.5';

                    // Its answer is a redirect back here, which is not followed: that is how it says yes.
                    fetch(link.href, { credentials: 'same-origin', redirect: 'manual' }).then(function (answer) {
                        if (answer.type !== 'opaqueredirect') {
                            throw new Error();
                        }
                        done.remove();
                    }).catch(function () {
                        done.style.opacity = '';
                    });
                });
            });

            document.querySelectorAll('[data-wsms-v8-open]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (dialog && typeof dialog.showModal === 'function') {
                        dialog.showModal();
                    } else if (dialog) {
                        dialog.setAttribute('open', '');
                    }
                });
            });

            if (dialog) {
                dialog.querySelector('[data-wsms-v8-close]').addEventListener('click', function () {
                    dialog.close ? dialog.close() : dialog.removeAttribute('open');
                });

                dialog.querySelector('form').addEventListener('submit', function () {
                    var submit = dialog.querySelector('[data-wsms-v8-busy]');
                    submit.disabled = true;
                    submit.textContent = submit.getAttribute('data-wsms-v8-busy');
                    dialog.querySelector('[data-wsms-v8-close]').disabled = true;
                });

                dialog.addEventListener('cancel', function (event) {
                    if (dialog.querySelector('[data-wsms-v8-busy]').disabled) {
                        event.preventDefault();
                    }
                });
            }

            document.querySelectorAll('[data-wsms-v8-copy]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var text = button.getAttribute('data-wsms-v8-copy');
                    var done = function () {
                        var copied = button.parentNode.querySelector('.wsms-v8__copied');
                        if (copied) {
                            copied.hidden = false;
                        }
                    };

                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(text).then(done);
                    } else {
                        var area = document.createElement('textarea');
                        area.value = text;
                        document.body.appendChild(area);
                        area.select();
                        document.execCommand('copy');
                        document.body.removeChild(area);
                        done();
                    }
                });
            });
        })();
    </script>
<?php endif; ?>
