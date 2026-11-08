<?php
if (!defined('ABSPATH')) {
    exit;
}
?>
        </main>
    </div>

    <!-- Mobile menu toggle -->
    <button type="button"
            class="ac-mobile-toggle"
            id="ac-mobile-toggle"
            aria-label="<?php esc_attr_e('Open AgenticCart navigation', 'agenticcart-core'); ?>"
            aria-controls="ac-sidebar"
            aria-expanded="false">
        <span class="dashicons dashicons-menu" aria-hidden="true"></span>
    </button>
</div>
<?php // The sidebar toggle moved into assets/admin/admin.js - scripts belong in
      // an enqueued file, not printed into the page. ?>
