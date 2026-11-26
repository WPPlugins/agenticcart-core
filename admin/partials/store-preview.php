<?php
/**
 * Not connected yet: this shop inside an AI assistant, what its product data lacks, and the way in.
 * Worked out on this site (classes/admin/class-agentic-store-preview.php); nothing is sent.
 *
 * Expects $agenticcart_notice from admin/dashboard.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once AGENTICCART_PLUGIN_DIR . 'classes/admin/class-agentic-store-preview.php';
$agenticcart_scene = AgenticCart_Store_Preview::scene();
$agenticcart_check = AgenticCart_Store_Preview::check();
$agenticcart_first = $agenticcart_scene['products'][0];
$agenticcart_start = AgenticCart_Store_Preview::start_url();

// One product picture: the shop's own, a drawn example, or the first letter.
$agenticcart_pic = function (array $agenticcart_p) {
    if ($agenticcart_p['image'] !== '') {
        echo '<span class="agc-pic"><img src="' . esc_url($agenticcart_p['image']) . '" alt="" loading="lazy"></span>';
        return;
    }
    $agenticcart_art = array(
        'lamp' => 'M24 20h16l6 18H18zM32 38v16M22 56h20',
        'mug' => 'M16 22h26v24a8 8 0 0 1-8 8H24a8 8 0 0 1-8-8zM42 28h4a7 7 0 0 1 0 14h-4',
        'stand' => 'M14 24h36M18 24 28 50h18M28 50H16M38 24l6 26',
    );
    if (isset($agenticcart_art[$agenticcart_p['art']])) {
        echo '<span class="agc-pic art"><svg viewBox="0 0 64 72" aria-hidden="true"><path d="' . esc_attr($agenticcart_art[$agenticcart_p['art']]) . '"></path></svg></span>';
        return;
    }
    $agenticcart_letter = function_exists('mb_substr') ? mb_strtoupper(mb_substr($agenticcart_p['title'], 0, 1)) : strtoupper(substr($agenticcart_p['title'], 0, 1));
    echo '<span class="agc-pic letter">' . esc_html($agenticcart_letter) . '</span>';
};
?>

<section class="agc-hero agc-intro" aria-labelledby="agc-intro-h">
    <div class="agc-hero-t">
        <h1 id="agc-intro-h"><span><?php esc_html_e('AI asks.', 'agenticcart-core'); ?></span> <span><?php esc_html_e('Your products answer.', 'agenticcart-core'); ?></span></h1>
        <p>
            <?php
            if ($agenticcart_scene['total'] > 0) {
                echo esc_html(sprintf(
                    /* translators: %s: number of products. */
                    _n('Shoppers ask ChatGPT, Claude and Gemini what to buy. AgenticCart puts your %s product in front of them, and they pay in your own checkout.', 'Shoppers ask ChatGPT, Claude and Gemini what to buy. AgenticCart puts your %s products in front of them, and they pay in your own checkout.', $agenticcart_scene['total'], 'agenticcart-core'),
                    number_format_i18n($agenticcart_scene['total'])
                ));
            } else {
                esc_html_e('Shoppers ask ChatGPT, Claude and Gemini what to buy. AgenticCart puts your products in front of them, and they pay in your own checkout.', 'agenticcart-core');
            }
            ?>
        </p>
        <div class="agc-actions">
            <a class="agc-btn agc-btn-primary agc-btn-lg" href="<?php echo esc_url($agenticcart_start); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Check my store for free', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
            <a class="agc-btn agc-btn-ghost agc-btn-lg" href="#agc-connect"><?php esc_html_e('I have a connect code', 'agenticcart-core'); ?></a>
        </div>
        <p class="agc-hint"><?php esc_html_e('You see the result before you create an account.', 'agenticcart-core'); ?></p>
    </div>

    <div class="agc-pv" data-scene="chat" data-step="6">
        <div class="agc-pv-tabs" role="group" aria-label="<?php esc_attr_e('Preview', 'agenticcart-core'); ?>">
            <button type="button" data-to="chat" aria-pressed="true"><?php esc_html_e('ChatGPT & Claude', 'agenticcart-core'); ?></button>
            <button type="button" data-to="store" aria-pressed="false"><?php esc_html_e('AI Storefront', 'agenticcart-core'); ?></button>
            <button type="button" data-to="feed" aria-pressed="false"><?php esc_html_e('Google & Gemini', 'agenticcart-core'); ?></button>
        </div>

        <p class="screen-reader-text">
            <?php
            echo esc_html(sprintf(
                /* translators: 1: shopper question, 2: product names. */
                __('Preview: a shopper asks "%1$s" and the assistant shows %2$s with price and checkout in your shop.', 'agenticcart-core'),
                $agenticcart_scene['question'],
                implode(', ', array_column($agenticcart_scene['products'], 'title'))
            ));
            ?>
        </p>

        <div class="agc-pv-body" aria-hidden="true">
            <!-- In an assistant -->
            <div class="agc-sc" data-sc="chat">
                <p class="agc-say s1"><?php echo esc_html($agenticcart_scene['question']); ?></p>
                <div class="agc-ans s3">
                    <span class="agc-ans-ic"><?php AgenticCart_Admin::icon('spark'); ?></span>
                    <div>
                        <p><?php echo esc_html($agenticcart_scene['answer']); ?></p>
                        <div class="agc-pcards">
                            <?php foreach ($agenticcart_scene['products'] as $agenticcart_p) : ?>
                            <span class="agc-pcard"><?php $agenticcart_pic($agenticcart_p); ?><b><?php echo esc_html($agenticcart_p['title']); ?></b><i><?php echo esc_html($agenticcart_p['price']); ?></i></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <div class="agc-dots s2"><i></i><i></i><i></i></div>
                <p class="agc-say s4"><?php esc_html_e('The first one, please.', 'agenticcart-core'); ?></p>
                <div class="agc-cart s5">
                    <?php $agenticcart_pic($agenticcart_first); ?>
                    <span><b><?php echo esc_html($agenticcart_first['title']); ?></b><i><?php echo esc_html('1 × ' . $agenticcart_first['price']); ?></i></span>
                    <em><?php
                        /* translators: %s: domain of the shop. */
                        echo esc_html(sprintf(__('Checkout at %s', 'agenticcart-core'), $agenticcart_scene['host']));
                    ?></em>
                </div>
            </div>

            <!-- On the AI Storefront -->
            <div class="agc-sc" data-sc="store">
                <div class="agc-bar"><i></i><i></i><i></i><span><?php echo esc_html('chat.' . $agenticcart_scene['host']); ?></span></div>
                <p class="agc-store-h"><?php
                    /* translators: %s: shop name. */
                    echo esc_html(sprintf(__('What can %s find for you?', 'agenticcart-core'), $agenticcart_scene['shop']));
                ?></p>
                <div class="agc-pcards">
                    <?php foreach ($agenticcart_scene['products'] as $agenticcart_p) : ?>
                    <span class="agc-pcard"><?php $agenticcart_pic($agenticcart_p); ?><b><?php echo esc_html($agenticcart_p['title']); ?></b><i><?php echo esc_html($agenticcart_p['price']); ?></i></span>
                    <?php endforeach; ?>
                </div>
                <div class="agc-ask"><span><?php esc_html_e('Ask about size, material, delivery …', 'agenticcart-core'); ?></span></div>
            </div>

            <!-- In a product feed -->
            <div class="agc-sc" data-sc="feed">
                <p class="agc-feed-h"><?php echo esc_html($agenticcart_scene['search']); ?></p>
                <?php foreach ($agenticcart_scene['products'] as $agenticcart_p) : ?>
                <div class="agc-feed">
                    <?php $agenticcart_pic($agenticcart_p); ?>
                    <span><b><?php echo esc_html($agenticcart_p['title']); ?></b><i><?php echo esc_html($agenticcart_scene['host']); ?></i></span>
                    <em><?php echo esc_html($agenticcart_p['price']); ?></em>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <p class="agc-pv-f"><span class="agc-st ok"><?php echo esc_html($agenticcart_scene['example'] ? __('Preview with example products', 'agenticcart-core') : __('Preview with your products', 'agenticcart-core')); ?></span><span><?php esc_html_e('Made on this site. Nothing has been sent.', 'agenticcart-core'); ?></span></p>
    </div>
</section>

<?php if ($agenticcart_check['checked'] > 0) : ?>
<section class="agc-card" aria-labelledby="agc-chk-h">
    <div class="agc-card-h">
        <h2 id="agc-chk-h"><?php esc_html_e('What assistants can\'t tell about your products yet', 'agenticcart-core'); ?></h2>
        <small class="agc-hint"><?php
            echo esc_html($agenticcart_check['total'] > $agenticcart_check['checked']
                /* translators: %s: number of products. */
                ? sprintf(__('Checked on this site: your %s newest products', 'agenticcart-core'), number_format_i18n($agenticcart_check['checked']))
                /* translators: %s: number of products. */
                : sprintf(_n('Checked on this site: your %s product', 'Checked on this site: your %s products', $agenticcart_check['checked'], 'agenticcart-core'), number_format_i18n($agenticcart_check['checked'])));
        ?></small>
    </div>
    <?php if ($agenticcart_check['findings']) : ?>
    <ul class="agc-chk">
        <?php foreach ($agenticcart_check['findings'] as $agenticcart_f) : ?>
        <li>
            <b><?php echo esc_html(number_format_i18n($agenticcart_f['n'])); ?></b>
            <span class="agc-chk-l"><?php
                echo esc_html(sprintf(
                    /* translators: 1: number of checked products, 2: finding, for example "no brand". The number of products concerned stands before it. */
                    _n('of %1$s products has %2$s', 'of %1$s products have %2$s', $agenticcart_f['n'], 'agenticcart-core'),
                    number_format_i18n($agenticcart_check['checked']),
                    $agenticcart_f['label']
                ));
            ?></span>
            <span class="agc-st <?php echo esc_attr($agenticcart_f['ours'] ? 'ok' : ''); ?>"><?php echo esc_html($agenticcart_f['fix']); ?></span>
            <i class="agc-chk-m" aria-hidden="true"><i style="width:<?php echo esc_attr((string) max(2, round(100 * $agenticcart_f['n'] / $agenticcart_check['checked']))); ?>%"></i></i>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php else : ?>
    <p class="agc-text"><?php esc_html_e('Your products have pictures, categories, facts, brands and barcode numbers. Assistants can work with that.', 'agenticcart-core'); ?></p>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="agc-card" aria-labelledby="agc-seo-h">
    <div class="agc-card-h">
        <h2 id="agc-seo-h"><?php esc_html_e('What AI SEO makes of one product', 'agenticcart-core'); ?></h2>
        <span class="agc-st"><?php esc_html_e('Example', 'agenticcart-core'); ?></span>
    </div>
    <div class="agc-ba">
        <div>
            <small><?php esc_html_e('In the shop', 'agenticcart-core'); ?></small>
            <dl class="agc-rows">
                <div><dt><?php esc_html_e('Title', 'agenticcart-core'); ?></dt><dd><?php esc_html_e('Ceramic mug, matte blue', 'agenticcart-core'); ?></dd></div>
                <div><dt><?php esc_html_e('Description', 'agenticcart-core'); ?></dt><dd><?php esc_html_e('Handmade, with a matte glaze. Dishwasher safe, holds 350 ml.', 'agenticcart-core'); ?></dd></div>
                <div><dt><?php esc_html_e('Category', 'agenticcart-core'); ?></dt><dd><?php esc_html_e('Uncategorized', 'agenticcart-core'); ?></dd></div>
            </dl>
        </div>
        <div class="after">
            <small><?php esc_html_e('For AI assistants', 'agenticcart-core'); ?></small>
            <dl class="agc-rows">
                <div><dt><?php esc_html_e('Category', 'agenticcart-core'); ?></dt><dd>Home &amp; Garden &gt; Kitchen &amp; Dining &gt; Tableware &gt; Drinkware &gt; Mugs</dd></div>
                <div><dt><?php esc_html_e('Facts', 'agenticcart-core'); ?></dt><dd><?php esc_html_e('Blue, ceramic, matte, handmade, 350 ml, dishwasher safe', 'agenticcart-core'); ?></dd></div>
                <div><dt><?php esc_html_e('Good for', 'agenticcart-core'); ?></dt><dd><?php esc_html_e('Coffee at your desk, a small gift', 'agenticcart-core'); ?></dd></div>
                <div><dt><?php esc_html_e('Shoppers ask', 'agenticcart-core'); ?></dt><dd><?php esc_html_e('handmade blue mug for the dishwasher', 'agenticcart-core'); ?></dd></div>
            </dl>
        </div>
    </div>
    <p class="agc-hint"><?php esc_html_e('Facts come from your own texts. Your titles, descriptions and prices stay as they are.', 'agenticcart-core'); ?></p>
</section>

<section class="agc-card agc-connect" id="agc-connect" aria-labelledby="agc-con-h">
    <?php
    if ($agenticcart_notice) {
        $agenticcart_note = $agenticcart_notice;
        include plugin_dir_path(__FILE__) . 'note.php';
    }
    ?>
    <div class="agc-connect-g">
        <div>
            <h2 id="agc-con-h"><?php esc_html_e('Connect your store', 'agenticcart-core'); ?></h2>
            <ol class="agc-steps">
                <li class="on"><b><?php esc_html_e('Create your account', 'agenticcart-core'); ?></b><span><?php esc_html_e('Start with the free check of your store. Every plan has a free trial.', 'agenticcart-core'); ?></span></li>
                <li><b><?php esc_html_e('Get your connect code', 'agenticcart-core'); ?></b><span><?php esc_html_e('In AgenticCart, open Store settings and choose Get connect code. It works once and expires after 30 minutes.', 'agenticcart-core'); ?></span></li>
                <li><b><?php esc_html_e('Paste it here, then your license key', 'agenticcart-core'); ?></b><span><?php esc_html_e('Your products start syncing right after.', 'agenticcart-core'); ?></span></li>
            </ol>
        </div>
        <form method="post" action="#agc-connect" class="agc-connect-f">
            <?php wp_nonce_field('agenticcart_connect_store'); ?>
            <label for="connect_code"><?php esc_html_e('Connect code', 'agenticcart-core'); ?></label>
            <input type="text" name="connect_code" id="connect_code" value="" class="agc-inp agc-code" placeholder="ABCD-EFGH" autocomplete="off" spellcheck="false" inputmode="text" maxlength="9" required>
            <button type="submit" name="agenticcart_connect_store" class="agc-btn agc-btn-primary agc-btn-wide"><?php esc_html_e('Connect store', 'agenticcart-core'); ?></button>
            <a class="agc-btn agc-btn-ghost agc-btn-wide" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/domains')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get connect code', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
            <p class="agc-hint"><?php esc_html_e('New to AgenticCart?', 'agenticcart-core'); ?> <a href="<?php echo esc_url($agenticcart_start); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Check my store for free', 'agenticcart-core'); ?></a></p>
        </form>
    </div>
</section>
