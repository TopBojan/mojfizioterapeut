<?php
mf_calendly_sync_user();
$appointments = mf_calendly_appointments();

if (!$appointments) {
    return;
}
?>
<section class="guide-appointments">
    <h2 class="heading h4">Zakazani termini</h2>
    <ul class="guide-appointments-list">
        <?php foreach ($appointments as $item) : ?>
            <li>
                <strong><?php echo esc_html(wp_date('d.m.Y. \u H:i', (int) $item['start'])); ?></strong>
                <?php if (!empty($item['name'])) : ?>
                    <span><?php echo esc_html($item['name']); ?></span>
                <?php endif; ?>
                <span class="guide-appointments-links">
                    <?php if (!empty($item['reschedule_url'])) : ?>
                        <a href="<?php echo esc_url($item['reschedule_url']); ?>" target="_blank" rel="noopener">Promeni termin</a>
                    <?php endif; ?>
                    <?php if (!empty($item['cancel_url'])) : ?>
                        <a href="<?php echo esc_url($item['cancel_url']); ?>" target="_blank" rel="noopener">Otkaži</a>
                    <?php endif; ?>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
