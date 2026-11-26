<?php
/**
 * One message line. Expects $agenticcart_note = array('type' => success|info|warn|err, 'title' => '', 'message' => '', 'link' => array(url, label)).
 */

if (!defined('ABSPATH')) {
    exit;
}

$agenticcart_note_type = (string) ($agenticcart_note['type'] ?? 'info');
$agenticcart_note_class = array('success' => 'ok', 'error' => 'err', 'warning' => 'warn')[$agenticcart_note_type] ?? $agenticcart_note_type;
$agenticcart_note_icon = $agenticcart_note_class === 'ok' ? 'check' : ($agenticcart_note_class === 'info' ? 'info' : 'alert');
?>
<div class="agc-note <?php echo esc_attr($agenticcart_note_class); ?>" role="<?php echo esc_attr($agenticcart_note_class === 'err' ? 'alert' : 'status'); ?>">
    <?php AgenticCart_Admin::icon($agenticcart_note_icon); ?>
    <p>
        <?php if (!empty($agenticcart_note['title'])) : ?><b><?php echo esc_html($agenticcart_note['title']); ?></b><?php endif; ?>
        <?php echo esc_html((string) ($agenticcart_note['message'] ?? '')); ?>
    </p>
    <?php if (!empty($agenticcart_note['link'])) : ?>
        <a class="agc-btn agc-btn-ghost agc-btn-sm" href="<?php echo esc_url($agenticcart_note['link'][0]); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($agenticcart_note['link'][1]); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
    <?php endif; ?>
</div>
