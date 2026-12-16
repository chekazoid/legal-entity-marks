<?php defined('ABSPATH') || exit;

$clem_rules = clem_plugin()->brands->get_rules();
settings_errors('clem_brands');
?>
<div class="wrap">
    <h1><?php echo esc_html__('Media Brands', 'chekazoid-legal-entity-marks'); ?></h1>

    <p class="description" style="max-width:820px">
        <?php echo esc_html__('The Ministry of Justice lists media outlets by their legal names, such as "Online Publication Verstka Media." Articles often use a brand name such as "Verstka." Use these rules to map brands to registry names. You can edit the built-in rules and add your own.', 'chekazoid-legal-entity-marks'); ?>
    </p>

    <table class="widefat" style="max-width:820px;margin-bottom:12px">
        <tbody>
            <tr>
                <td><strong><?php echo esc_html__('Search in Name', 'chekazoid-legal-entity-marks'); ?></strong></td>
                <td><?php echo esc_html__('Enter a part of the official name to match a registry entry. A count of', 'chekazoid-legal-entity-marks'); ?> <em><?php echo esc_html__('0 entries', 'chekazoid-legal-entity-marks'); ?></em><?php echo esc_html__('means the rule matches no registry entries.', 'chekazoid-legal-entity-marks'); ?></td>
            </tr>
            <tr>
                <td><strong><?php echo esc_html__('General Aliases', 'chekazoid-legal-entity-marks'); ?></strong></td>
                <td><?php echo esc_html__('Matches quoted and unquoted names. Use these for distinctive brands such as DOXA, Meduza, and Radio Liberty.', 'chekazoid-legal-entity-marks'); ?></td>
            </tr>
            <tr>
                <td><strong><?php echo esc_html__('Quoted Only', 'chekazoid-legal-entity-marks'); ?></strong></td>
                <td><?php echo esc_html__('Matches names in quotation marks. Use this for brand names that are common words, such as "Kholod" (Russian for "cold"). Inflected forms of names such as "Verstka" are matched in quotes.', 'chekazoid-legal-entity-marks'); ?></td>
            </tr>
        </tbody>
    </table>

    <form method="post">
        <?php wp_nonce_field('clem_save_brands', 'clem_brands_nonce'); ?>

        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th style="width:22%"><?php echo esc_html__('Search in Name', 'chekazoid-legal-entity-marks'); ?></th>
                    <th style="width:20%"><?php echo esc_html__('General Aliases', 'chekazoid-legal-entity-marks'); ?></th>
                    <th style="width:20%"><?php echo esc_html__('Quoted Only', 'chekazoid-legal-entity-marks'); ?></th>
                    <th><?php echo esc_html__('Note', 'chekazoid-legal-entity-marks'); ?></th>
                    <th style="width:80px"><?php echo esc_html__('Entries', 'chekazoid-legal-entity-marks'); ?></th>
                    <th style="width:60px"><?php echo esc_html__('Enabled', 'chekazoid-legal-entity-marks'); ?></th>
                    <th style="width:60px"><?php echo esc_html__('Delete', 'chekazoid-legal-entity-marks'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($clem_rules as $clem_i => $clem_rule) :
                    $clem_hits = clem_plugin()->brands->count_matches($clem_rule['match']); ?>
                <tr<?php echo $clem_hits === 0 ? ' style="background:#fff4f4"' : ''; ?>>
                    <td>
                        <input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][match]"
                               value="<?php echo esc_attr($clem_rule['match']); ?>">
                    </td>
                    <td>
                        <input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][aliases]"
                               value="<?php echo esc_attr(implode(', ', $clem_rule['aliases'])); ?>"
                               placeholder="<?php echo esc_attr__('separated by commas', 'chekazoid-legal-entity-marks'); ?>">
                    </td>
                    <td>
                        <input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][quoted]"
                               value="<?php echo esc_attr(implode(', ', $clem_rule['quoted'])); ?>"
                               placeholder="<?php echo esc_attr__('separated by commas', 'chekazoid-legal-entity-marks'); ?>">
                    </td>
                    <td>
                        <input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][note]"
                               value="<?php echo esc_attr($clem_rule['note']); ?>">
                        <input type="text" style="width:100%;margin-top:4px"
                               name="clem_brand[<?php echo esc_html($clem_i); ?>][status]"
                               value="<?php echo esc_attr($clem_rule['status']); ?>"
                               placeholder="<?php echo esc_attr__('custom footnote wording (optional)', 'chekazoid-legal-entity-marks'); ?>">
                    </td>
                    <td style="text-align:center">
                        <?php if ($clem_hits === 0) : ?>
                            <strong style="color:#b32d2e" title="<?php echo esc_attr__('This rule matches no registry entries', 'chekazoid-legal-entity-marks'); ?>">0</strong>
                        <?php else : ?>
                            <?php echo (int) $clem_hits; ?>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center">
                        <input type="checkbox" name="clem_brand[<?php echo esc_html($clem_i); ?>][enabled]" value="1"
                               <?php checked($clem_rule['enabled']); ?>>
                    </td>
                    <td style="text-align:center">
                        <input type="checkbox" name="clem_brand[<?php echo esc_html($clem_i); ?>][delete]" value="1">
                    </td>
                </tr>
                <?php endforeach; ?>

                <?php // три пустые строки для новых правил
                for ($clem_n = 0; $clem_n < 3; $clem_n++) : $clem_i = count($clem_rules) + $clem_n; ?>
                <tr>
                    <td><input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][match]" placeholder="<?php echo esc_attr__('portion of the registry name', 'chekazoid-legal-entity-marks'); ?>"></td>
                    <td><input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][aliases]" placeholder="<?php echo esc_attr__('separated by commas', 'chekazoid-legal-entity-marks'); ?>"></td>
                    <td><input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][quoted]" placeholder="<?php echo esc_attr__('separated by commas', 'chekazoid-legal-entity-marks'); ?>"></td>
                    <td>
                        <input type="text" style="width:100%" name="clem_brand[<?php echo esc_html($clem_i); ?>][note]">
                        <input type="text" style="width:100%;margin-top:4px"
                               name="clem_brand[<?php echo esc_html($clem_i); ?>][status]"
                               placeholder="<?php echo esc_attr__('custom footnote wording (optional)', 'chekazoid-legal-entity-marks'); ?>">
                    </td>
                    <td></td>
                    <td style="text-align:center"><input type="checkbox" name="clem_brand[<?php echo esc_html($clem_i); ?>][enabled]" value="1" checked></td>
                    <td></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <?php submit_button(__('Save and Apply', 'chekazoid-legal-entity-marks')); ?>
        <p class="description">
            <?php echo esc_html__('Rescan your articles on the Scanner page after saving. Aliases affect which mentions are found.', 'chekazoid-legal-entity-marks'); ?>
        </p>
    </form>
</div>
