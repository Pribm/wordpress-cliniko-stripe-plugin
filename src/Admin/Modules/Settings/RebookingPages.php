<?php

namespace App\Admin\Modules\Settings;

use App\Model\AppointmentType;
use App\Widgets\ClinikoForm\RebookingDestinations;

if (!defined('ABSPATH')) {
    exit;
}

final class RebookingPages
{
    private const SLUG = 'wp-cliniko-rebooking-pages';
    private const ACTION = 'wp_cliniko_rebooking_destination';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'registerPage']);
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
    }

    public static function registerPage(): void
    {
        add_submenu_page('wp-cliniko-stripe-settings', 'Returning Patient Booking Pages', 'Returning Patient Pages',
            'manage_options', self::SLUG, [self::class, 'render']);
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::SLUG);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to change booking destinations.');
        }

        $typeId = (string) ($_POST['appointment_type'] ?? '');
        check_admin_referer(self::ACTION . '_' . $typeId);
        $saved = RebookingDestinations::replace($typeId, (int) ($_POST['booking_page'] ?? 0), (int) ($_POST['current_page'] ?? 0));
        wp_safe_redirect(add_query_arg('destination', $saved ? 'saved' : 'changed', self::url()));
        exit;
    }

    public static function render(): void
    {
        $candidates = RebookingDestinations::candidates();
        $labels = [];
        $available = true;
        try {
            foreach (AppointmentType::all(cliniko_client(true), true) as $type) {
                $labels[$type->getId()] = (string) $type->getName();
            }
        } catch (\Throwable $error) {
            $available = false;
        }
        foreach (array_keys($candidates) as $typeId) {
            $labels[$typeId] ??= 'Appointment type ' . $typeId;
        }
        natcasesort($labels);
        $notice = (string) ($_GET['destination'] ?? '');
        ?>
        <div class="wrap">
            <h1>Returning Patient Booking Pages</h1>
            <p>In Elementor, turn on <strong>Use this page for returning patients</strong> below <strong>Appointment Type</strong> or <strong>Appointment type when matched</strong> under Return Policy. The first eligible page becomes that type’s booking destination.</p>
            <?php if ($notice === 'saved') : ?>
                <div class="notice notice-success"><p>Booking destination saved.</p></div>
            <?php elseif ($notice === 'changed') : ?>
                <div class="notice notice-warning"><p>The destination or available pages changed. Check the list and try again.</p></div>
            <?php endif; ?>
            <?php if (!$available) : ?>
                <div class="notice notice-warning"><p>Cliniko appointment types are temporarily unavailable. Configured pages are shown below.</p></div>
            <?php endif; ?>
            <table class="widefat striped">
                <thead><tr><th>Appointment type</th><th>Booking page</th><th>Choose another enabled page</th></tr></thead>
                <tbody>
                    <?php foreach ($labels as $typeId => $label) : ?>
                        <?php $current = RebookingDestinations::pageId((string) $typeId); ?>
                        <tr>
                            <th scope="row"><?php echo esc_html($label); ?></th>
                            <td><?php if ($current > 0) : ?>
                                <a href="<?php echo esc_url((string) get_permalink($current)); ?>"><?php echo esc_html(get_the_title($current)); ?></a>
                            <?php else : ?>
                                No booking page assigned
                            <?php endif; ?></td>
                            <td>
                                <?php if (count($candidates[$typeId] ?? []) > ($current > 0 ? 1 : 0)) : ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                        <?php wp_nonce_field(self::ACTION . '_' . $typeId); ?>
                                        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                                        <input type="hidden" name="appointment_type" value="<?php echo esc_attr((string) $typeId); ?>">
                                        <input type="hidden" name="current_page" value="<?php echo esc_attr((string) $current); ?>">
                                        <select name="booking_page" aria-label="<?php echo esc_attr('Booking page for ' . $label); ?>" required>
                                            <option value="">Choose a page</option>
                                            <?php foreach ($candidates[$typeId] as $candidate) : ?>
                                                <?php if ($candidate !== $current) : ?>
                                                    <option value="<?php echo esc_attr((string) $candidate); ?>"><?php echo esc_html(get_the_title($candidate)); ?></option>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="button" type="submit"><?php echo $current > 0 ? 'Replace destination' : 'Set destination'; ?></button>
                                    </form>
                                <?php else : ?>
                                    <span aria-hidden="true">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($labels === []) : ?><tr><td colspan="3">No appointment types to display.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
