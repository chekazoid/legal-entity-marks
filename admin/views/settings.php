<?php defined('ABSPATH') || exit;

$clem_settings = clem_plugin()->get_settings();
settings_errors('clem_settings');

$clem_all_post_types = get_post_types(['public' => true], 'objects');
?>
<div class="wrap">
    <h1><?php echo esc_html__('Marking Settings', 'chekazoid-legal-entity-marks'); ?></h1>

    <form method="post">
        <?php wp_nonce_field('clem_save_settings', 'clem_settings_nonce'); ?>

        <table class="form-table">
            <tr>
                <th scope="row"><?php echo esc_html__('Registry Categories', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <?php foreach ($clem_all_post_types as $clem_pt) : ?>
                        <label style="display:block;margin-bottom:4px">
                            <input type="checkbox" name="clem_post_types[]"
                                   value="<?php echo esc_attr($clem_pt->name); ?>"
                                   <?php checked(in_array($clem_pt->name, $clem_settings['post_types'], true)); ?>>
                            <?php echo esc_html($clem_pt->label); ?> <code>(<?php echo esc_html($clem_pt->name); ?>)</code>
                        </label>
                    <?php endforeach; ?>
                    <p class="description"><?php echo esc_html__('Choose which types of entries to scan for and mark.', 'chekazoid-legal-entity-marks'); ?></p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Site Profile', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <?php foreach (CLEM_Plugin::get_presets() as $clem_key => $clem_preset) : ?>
                        <label style="display:block;margin-bottom:6px">
                            <input type="radio" name="clem_preset" value="<?php echo esc_attr($clem_key); ?>"
                                   <?php checked($clem_settings['preset'], $clem_key); ?>>
                            <strong><?php echo esc_html($clem_preset['label']); ?></strong>
                            <span class="description"><?php echo esc_html($clem_preset['hint']); ?></span>
                        </label>
                    <?php endforeach; ?>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Registries', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <?php
                    $clem_registry_labels = [
                        'inoagent'    => __('Foreign Agents', 'chekazoid-legal-entity-marks'),
                        'extremist'   => __('Extremist Organizations', 'chekazoid-legal-entity-marks'),
                        'terrorist'   => __('Terrorist Organizations', 'chekazoid-legal-entity-marks'),
                        'undesirable' => __('Undesirable Organizations', 'chekazoid-legal-entity-marks'),
                    ];
                    $clem_manual = $clem_settings['preset'] === 'manual';
                    ?>
                    <table class="widefat" style="max-width:560px">
                        <thead>
                            <tr>
                                <th><?php echo esc_html__('Registry', 'chekazoid-legal-entity-marks'); ?></th>
                                <th style="width:110px;text-align:center"><?php echo esc_html__('Mark', 'chekazoid-legal-entity-marks'); ?></th>
                                <th style="width:130px;text-align:center"><?php echo esc_html__('Monitor', 'chekazoid-legal-entity-marks'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($clem_registry_labels as $clem_key => $clem_label) :
                            $clem_is_marked = in_array($clem_key, $clem_settings['mark_registries'], true); ?>
                            <tr>
                                <td><?php echo esc_html($clem_label); ?></td>
                                <td style="text-align:center">
                                    <input type="checkbox" class="clem-mark" data-registry="<?php echo esc_attr($clem_key); ?>"
                                           name="clem_mark_registries[]"
                                           value="<?php echo esc_attr($clem_key); ?>"
                                           <?php checked($clem_is_marked); ?>
                                           <?php disabled(!$clem_manual); ?>>
                                </td>
                                <td style="text-align:center">
                                    <?php // Маркируемый реестр отслеживается по определению, галочку не снять ?>
                                    <input type="checkbox" class="clem-track" data-registry="<?php echo esc_attr($clem_key); ?>"
                                           name="clem_track_registries[]"
                                           value="<?php echo esc_attr($clem_key); ?>"
                                           <?php checked(in_array($clem_key, $clem_settings['track_registries'], true)); ?>
                                           <?php disabled(!$clem_manual || $clem_is_marked); ?>>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="description">
                        <strong><?php echo esc_html__('Mark', 'chekazoid-legal-entity-marks'); ?></strong> <?php echo esc_html__('- show a footnote in the article and an entry in the disclosure block.', 'chekazoid-legal-entity-marks'); ?><br>
                        <strong><?php echo esc_html__('Monitor', 'chekazoid-legal-entity-marks'); ?></strong> <?php echo esc_html__('- show mentions and links in the report. To add a mark to a specific article, choose "Always Mark" in its editor.', 'chekazoid-legal-entity-marks'); ?><br>
                        <?php echo esc_html__('Marked registries are monitored automatically. Changes take effect immediately without rescanning.', 'chekazoid-legal-entity-marks'); ?>
                        <br><em id="clem-preset-hint" <?php echo $clem_manual ? 'style="display:none"' : ''; ?>><?php echo esc_html__('Your selected profile controls these checkboxes. Choose "Manual" to change them individually.', 'chekazoid-legal-entity-marks'); ?></em>
                    </p>
                    <?php // Признак того, что галочки были доступны для правки: без него
                          // сохранение профиля не должно трогать сохранённые списки ?>
                    <input type="hidden" id="clem-registries-present" name="clem_registries_present"
                           value="1" <?php disabled(!$clem_manual); ?>>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Individuals: Rosfinmonitoring', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <select name="clem_fedsfm_people_mode">
                        <?php foreach (['off' => __('Disabled', 'chekazoid-legal-entity-marks'), 'track' => __('Monitor Only', 'chekazoid-legal-entity-marks'), 'mark' => __('Mark', 'chekazoid-legal-entity-marks')] as $clem_value => $clem_label) : ?>
                        <option value="<?php echo esc_attr($clem_value); ?>" <?php selected($clem_settings['fedsfm_people_mode'], $clem_value); ?>><?php echo esc_html($clem_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description" style="max-width:700px">
                        <?php echo esc_html__('Optional list of individuals from Observer. It is disabled by default for all site profiles. To download it, enable the registry service and enter a token. The list loads in background batches, followed by a scan of the article archive.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <p class="description" style="max-width:700px">
                        <?php echo esc_html__('Request a token from the service operator (the plugin author for the default service) and enter it in the Token field under Registry Service below. In Monitor Only mode, you can still mark individual mentions manually in the article editor.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <p class="description" style="max-width:700px">
                        <?php echo esc_html__('Matches require a full name, including a patronymic if listed. Surnames alone, initials, and partial names are excluded. Editors should verify matches because different people can share the same full name.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <?php
                    $clem_people_state = (array) get_option(CLEM_People::STATE, []);
                    $clem_people_success = (array) get_option(CLEM_People::SUCCESS, []);
                    if ($clem_settings['fedsfm_people_mode'] !== 'off') :
                        if (!empty($clem_people_state['error'])) : ?>
                        <p class="description" style="color:#b32d2e"><?php echo esc_html($clem_people_state['error']); ?> <?php echo esc_html__('To retry, save the settings or choose "Update Registries" on the Overview page.', 'chekazoid-legal-entity-marks'); ?></p>
                        <?php elseif (!empty($clem_people_state['running'])) : ?>
                        <p class="description"><?php echo esc_html__('Loading:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_people_state['offset']; ?> <?php echo esc_html__('of', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_people_state['total']; ?> <?php echo esc_html__('full names.', 'chekazoid-legal-entity-marks'); ?></p>
                        <?php endif;
                        if (!empty($clem_people_success['synced_at'])) : ?>
                        <p class="description"><?php echo esc_html__('Last successful sync:', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_people_success['synced_at']); ?><?php echo esc_html__('. Service snapshot:', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_people_success['fetched_at']); ?><?php echo esc_html__('. Full names:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_people_success['total']; ?>.</p>
                        <?php endif;
                    endif; ?>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Links Eligible for Removal', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <p class="description" style="max-width:640px;margin-bottom:8px">
                        <?php echo esc_html__('A link to an undesirable organization\'s resource can be interpreted as participation in its activities. Links to foreign agent sites can be marked. Choose which registries qualify for link removal.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <?php foreach ($clem_registry_labels as $clem_key => $clem_label) : ?>
                        <label style="display:inline-block;margin-right:16px">
                            <input type="checkbox" name="clem_link_registries[]"
                                   value="<?php echo esc_attr($clem_key); ?>"
                                   <?php checked(in_array($clem_key, $clem_settings['link_registries'], true)); ?>>
                            <?php echo esc_html($clem_label); ?>
                        </label>
                    <?php endforeach; ?>
                    <p class="description">
                        <?php echo esc_html__('Detected links always appear on the Links page. This setting controls which links can be removed.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Registry Service', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <p class="description" style="max-width:700px;margin-bottom:8px">
                        <?php echo esc_html__('Observer collects four public registries and supplies them to the plugin. The default service is run by plugin author Alexey Shliapuzhnikov. Registry updates and service checks send the server IP address and standard HTTP headers. Article content and detected mentions stay on your site.', 'chekazoid-legal-entity-marks'); ?>
                        <a href="<?php echo esc_url(CLEM_Channel::SERVICE_INFO . '#purpose-and-operator'); ?>"><?php echo esc_html__('Terms of Use', 'chekazoid-legal-entity-marks'); ?></a>.
                        <a href="<?php echo esc_url(CLEM_Channel::SERVICE_INFO . '#registry-requests'); ?>"><?php echo esc_html__('Privacy', 'chekazoid-legal-entity-marks'); ?></a>.
                    </p>
                    <label style="display:block;margin-bottom:8px">
                        <input type="checkbox" name="clem_channel_enabled" value="1"
                               <?php checked($clem_settings['channel_enabled']); ?>>
                        <?php echo esc_html__('Allow scheduled and manual requests to the service at this address', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description" style="max-width:700px">
                        <?php echo esc_html__('The plugin uses local data until you save your consent. To change the address, save the new HTTPS address first, then enable requests. A different server is subject to its operator\'s terms.', 'chekazoid-legal-entity-marks'); ?>
                    </p>

                    <p style="margin:0 0 6px">
                        <label for="clem-channel-url" style="display:inline-block;min-width:70px"><?php echo esc_html__('Address', 'chekazoid-legal-entity-marks'); ?></label>
                        <input type="url" id="clem-channel-url" name="clem_channel_url" class="regular-text"
                               value="<?php echo esc_attr($clem_settings['channel_url']); ?>"
                               placeholder="<?php echo esc_attr(CLEM_Channel::DEFAULT_URL); ?>">
                    </p>

                    <?php
                    // Токен на страницу не выводим: поле всегда пустое, а сохранённый
                    // остаётся, пока не введут новый или не отметят «удалить»
                    $clem_has_token   = clem_plugin()->channel->has_token();
                    $clem_from_config = clem_plugin()->channel->config_token() !== '';
                    ?>
                    <p style="margin:0 0 6px">
                        <label for="clem-channel-token" style="display:inline-block;min-width:70px"><?php echo esc_html__('Token', 'chekazoid-legal-entity-marks'); ?></label>
                        <input type="password" id="clem-channel-token" name="clem_channel_token"
                               class="regular-text" autocomplete="new-password"
                               placeholder="<?php echo $clem_has_token ? esc_attr__('saved, leave blank to keep it', 'chekazoid-legal-entity-marks') : esc_attr__('optional', 'chekazoid-legal-entity-marks'); ?>"
                               <?php disabled($clem_from_config); ?>>
                        <?php if ($clem_has_token && !$clem_from_config) : ?>
                            <label style="margin-left:10px">
                                <input type="checkbox" name="clem_channel_token_clear" value="1">
                                <?php echo esc_html__('remove', 'chekazoid-legal-entity-marks'); ?>
                            </label>
                        <?php endif; ?>
                    </p>
                    <p class="description" style="max-width:700px">
                        <strong><?php echo esc_html__('The four main registries do not require a token', 'chekazoid-legal-entity-marks'); ?></strong><?php echo esc_html__('. Their exports are public. Only the optional list of individuals from Rosfinmonitoring requires a token. The list downloads when you enable it.', 'chekazoid-legal-entity-marks'); ?>
                        <?php if ($clem_from_config) : ?>
                            <br><?php echo esc_html__('The token is set by the constant', 'chekazoid-legal-entity-marks'); ?> <code>CLEM_CHANNEL_TOKEN</code>
                            <?php echo esc_html__('in wp-config.php and takes precedence over this setting.', 'chekazoid-legal-entity-marks'); ?>
                        <?php else : ?>
                            <br><?php echo esc_html__('The token is stored in the site settings and is hidden on this page. To keep it outside the database, add this line to wp-config.php:', 'chekazoid-legal-entity-marks'); ?>
                            <code>define('CLEM_CHANNEL_TOKEN', '...');</code>
                        <?php endif; ?>
                    </p>

                    <p>
                        <button type="button" class="button" id="clem-check-channel" <?php disabled(!$clem_settings['channel_enabled']); ?>><?php echo esc_html__('Test Service Connection', 'chekazoid-legal-entity-marks'); ?></button>
                        <span id="clem-channel-status" class="clem-inline-status"></span>
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Updating and Uninstalling', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <p class="description" style="max-width:700px;margin-bottom:10px">
                        <strong><?php echo esc_html__('To update in place, upload the ZIP over the installed version.', 'chekazoid-legal-entity-marks'); ?></strong> <?php echo esc_html__('Go to Plugins > Add New > Upload Plugin, select the ZIP, and choose "Replace current with uploaded." Your settings, registries, and scan results are retained.', 'chekazoid-legal-entity-marks'); ?>
                        <br><?php echo esc_html__('When moving from an older GitHub ZIP to the directory version, deactivate the old plugin first. The new version migrates existing data on activation.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <label style="display:block">
                        <input type="checkbox" name="clem_delete_data" value="1"
                               <?php checked($clem_settings['delete_data_on_uninstall']); ?>>
                        <?php echo esc_html__('Remove all plugin data when deleting the plugin from WordPress', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description" style="max-width:700px">
                        <?php echo esc_html__('This is off by default. When you delete the plugin, registry entries, settings, and scan results stay in the database for a future reinstall. Enable this only to remove the plugin and all of its data.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Support Plugin Development', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <?php
                    $clem_payload       = clem_plugin()->channel->registration_payload();
                    $clem_registered_at = get_option('clem_registered_at', '');
                    ?>
                    <p class="description" style="max-width:700px;margin-bottom:10px">
                        <?php echo esc_html__('The plugin is free. Sharing usage statistics or registering your site is optional. Registry updates work whenever the registry service is enabled.', 'chekazoid-legal-entity-marks'); ?>
                    </p>

                    <label style="display:block;margin-bottom:6px">
                        <input type="checkbox" name="clem_stats_enabled" value="1"
                               <?php checked($clem_settings['stats_enabled']); ?>>
                        <?php echo esc_html__('Allow the plugin to send a random identifier and version to count installations', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description" style="max-width:700px;margin-bottom:14px">
                        <?php echo esc_html__('The installation counter is off by default. If you enable it along with the registry service, updates and service checks send a random installation identifier', 'chekazoid-legal-entity-marks'); ?>
                        <code><?php echo esc_html($clem_payload['install_id']); ?></code>
                        <?php echo esc_html__('and the plugin version. Clear the checkbox to stop sending the identifier.', 'chekazoid-legal-entity-marks'); ?>
                        <a href="<?php echo esc_url(CLEM_Channel::SERVICE_INFO . '#optional-installation-counter'); ?>"><?php echo esc_html__('Data Stored by the Counter', 'chekazoid-legal-entity-marks'); ?></a>.
                    </p>

                    <p style="margin-bottom:6px"><strong><?php echo esc_html__('Register Site', 'chekazoid-legal-entity-marks'); ?></strong></p>
                    <p class="description" style="max-width:700px;margin-bottom:8px">
                        <?php echo esc_html__('Site registration identifies your site so the author can notify you about important updates or registry problems. It sends these fields', 'chekazoid-legal-entity-marks'); ?>
                        <strong><?php echo esc_html__('only when you click the button', 'chekazoid-legal-entity-marks'); ?></strong> <?php echo esc_html__(':', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <table class="widefat" style="max-width:640px;margin-bottom:8px">
                        <tbody>
                            <tr><td style="width:190px"><?php echo esc_html__('Site URL', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><code><?php echo esc_html($clem_payload['site']); ?></code></td></tr>
                            <tr><td><?php echo esc_html__('Site Title', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><?php echo esc_html($clem_payload['name']); ?></td></tr>
                            <tr><td><?php echo esc_html__('Plugin Version', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><?php echo esc_html($clem_payload['plugin']); ?></td></tr>
                            <tr><td><?php echo esc_html__('WordPress Version', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><?php echo esc_html($clem_payload['wordpress']); ?></td></tr>
                            <tr><td><?php echo esc_html__('PHP Version', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><?php echo esc_html($clem_payload['php']); ?></td></tr>
                            <tr><td><?php echo esc_html__('Installation ID', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><code><?php echo esc_html($clem_payload['install_id']); ?></code></td></tr>
                            <tr><td><?php echo esc_html__('Contact Email', 'chekazoid-legal-entity-marks'); ?></td>
                                <td><input type="email" id="clem-register-email" class="regular-text"
                                           placeholder="<?php echo esc_attr__('optional field', 'chekazoid-legal-entity-marks'); ?>"></td></tr>
                        </tbody>
                    </table>
                    <p class="description" style="max-width:700px;margin-bottom:8px">
                        <?php echo esc_html__('Article content, matching results, and editorial data stay on your site.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <p>
                        <button type="button" class="button" id="clem-register-site" <?php disabled(!$clem_settings['channel_enabled']); ?>>
                            <?php echo $clem_registered_at ? esc_html__('Send Again', 'chekazoid-legal-entity-marks') : esc_html__('Send', 'chekazoid-legal-entity-marks'); ?>
                        </button>
                        <span id="clem-register-status" class="clem-inline-status">
                            <?php if ($clem_registered_at) : ?>
                                <?php echo esc_html__('Site registered successfully', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_registered_at); ?>
                            <?php endif; ?>
                        </span>
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Name Matching', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <label style="display:block;margin-bottom:4px">
                        <input type="checkbox" name="clem_match_word_forms" value="1"
                               <?php checked($clem_settings['match_word_forms']); ?>>
                        <?php echo esc_html__('Match inflected forms of names and surnames', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description" style="margin:0 0 10px">
                        <?php echo esc_html__('With this disabled, only the exact name in the registry is matched. Russian phrases such as "according to Ivanov" use inflected forms. Gender is accounted for, so women\'s surnames ending in a consonant are treated as invariable.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                    <p style="margin:0 0 4px"><strong><?php echo esc_html__('Surname-Only Mentions', 'chekazoid-legal-entity-marks'); ?></strong></p>
                    <select name="clem_surname_mode" style="max-width:100%">
                        <option value="confirmed" <?php selected($clem_settings['surname_mode'], 'confirmed'); ?>>
                            <?php echo esc_html__('Only if the full name also appears in the article (recommended)', 'chekazoid-legal-entity-marks'); ?>
                        </option>
                        <option value="off" <?php selected($clem_settings['surname_mode'], 'off'); ?>>
                            <?php echo esc_html__('Require a full first and last name', 'chekazoid-legal-entity-marks'); ?>
                        </option>
                        <option value="always" <?php selected($clem_settings['surname_mode'], 'always'); ?>>
                            <?php echo esc_html__('Always match surnames', 'chekazoid-legal-entity-marks'); ?>
                        </option>
                    </select>
                    <p class="description">
                        <?php echo esc_html__('Articles typically give the full name on first mention and use the surname after that. The recommended setting marks both "Lev Ponomarev said..." and "Ponomarev added..." when they appear together. It avoids marking an article about a different person named Ponomarev.', 'chekazoid-legal-entity-marks'); ?>
                        <br>
                        <?php echo esc_html__('Always matching surnames can flag unrelated people. The foreign agent registry contains 13 of the 24 most common Russian surnames. Rescan after changing this setting.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Foreign Agents in Quotes Only', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="clem_inoagent_context_only" value="1"
                               <?php checked($clem_settings['inoagent_context_only']); ?>>
                        <?php echo esc_html__('Mark foreign agents only when quoted or linked', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description">
                        <?php echo esc_html__('Plain surname mentions are left unmarked. This rule applies only to foreign agents.', 'chekazoid-legal-entity-marks'); ?>
                    </p>

                    <div style="margin-top:10px;padding-left:22px">
                        <p style="margin:0 0 4px"><strong><?php echo esc_html__('What triggers a mark:', 'chekazoid-legal-entity-marks'); ?></strong></p>
                        <?php
                        $clem_trigger_labels = [
                            'blockquote' => __('A blockquote or q element, including its introduction and caption', 'chekazoid-legal-entity-marks'),
                            'link'       => __('A paragraph containing a link, including its text and URL', 'chekazoid-legal-entity-marks'),
                            'quotes'     => __('A paragraph with direct speech in quotation marks', 'chekazoid-legal-entity-marks'),
                            'embed'      => __('An embedded social media post, including its introduction and caption', 'chekazoid-legal-entity-marks'),
                        ];
                        foreach ($clem_trigger_labels as $clem_key => $clem_label) : ?>
                            <label style="display:block;margin-bottom:4px">
                                <input type="checkbox" name="clem_context_triggers[]"
                                       value="<?php echo esc_attr($clem_key); ?>"
                                       <?php checked(!empty($clem_settings['context_triggers'][$clem_key])); ?>>
                                <?php echo esc_html($clem_label); ?>
                            </label>
                        <?php endforeach; ?>
                        <p class="description">
                            <?php echo esc_html__('Rescan after changing these rules. Matches are classified as quotes during scanning.', 'chekazoid-legal-entity-marks'); ?>
                        </p>
                    </div>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Custom Fields', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <?php $clem_efm = $clem_settings['extra_fields_mode']; ?>
                    <label style="display:block;margin-bottom:4px">
                        <input type="radio" name="clem_extra_fields_mode" value="off" <?php checked($clem_efm, 'off'); ?>>
                        <?php echo esc_html__('Scan only the post title and body', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <label style="display:block;margin-bottom:4px">
                        <input type="radio" name="clem_extra_fields_mode" value="selected" <?php checked($clem_efm, 'selected'); ?>>
                        <?php echo esc_html__('Scan selected fields', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <label style="display:block;margin-bottom:8px">
                        <input type="radio" name="clem_extra_fields_mode" value="all" <?php checked($clem_efm, 'all'); ?>>
                        <?php echo esc_html__('Scan all custom fields', 'chekazoid-legal-entity-marks'); ?>
                    </label>

                    <?php $clem_found = CLEM_Scanner::discover_meta_keys(); ?>
                    <?php if (empty($clem_found)) : ?>
                        <p class="description"><?php echo esc_html__('No text fields were found on this site.', 'chekazoid-legal-entity-marks'); ?></p>
                    <?php else : ?>
                        <div style="max-height:220px;overflow:auto;border:1px solid #dcdcde;padding:8px;max-width:640px">
                            <?php foreach ($clem_found as $clem_key => $clem_sample) : ?>
                                <label style="display:block;margin-bottom:6px">
                                    <input type="checkbox" name="clem_extra_fields[]"
                                           value="<?php echo esc_attr($clem_key); ?>"
                                           <?php checked(in_array($clem_key, $clem_settings['extra_fields'], true)); ?>>
                                    <code><?php echo esc_html($clem_key); ?></code>
                                    <span class="description">- <?php echo esc_html($clem_sample); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <p class="description">
                        <?php echo esc_html__('Themes often show a subtitle or lead outside the main article body, where the scanner cannot see them. Select any of the listed custom fields to include in the scan. Rescan after changing this setting.', 'chekazoid-legal-entity-marks'); ?>
                        <br>
                        <?php echo esc_html__('If the theme generates text without storing it in the database, use the filter', 'chekazoid-legal-entity-marks'); ?>
                        <code>clem_scan_extra_text</code>.
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Delisted Entries', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="clem_mark_excluded" value="1"
                               <?php checked($clem_settings['mark_excluded']); ?>>
                        <?php echo esc_html__('Also mark people and organizations removed from a registry', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description">
                        <?php echo esc_html__('By default, only current entries are marked. When this option is enabled, disclosures for delisted entries indicate their previous status, for example "formerly designated as a foreign agent (delisted on April 12, 2024)." Rescan after changing this setting.', 'chekazoid-legal-entity-marks'); ?>
                    </p>
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="clem_filter_priority"><?php echo esc_html__('Filter Priority', 'chekazoid-legal-entity-marks'); ?></label>
                </th>
                <td>
                    <input type="number" id="clem_filter_priority" name="clem_filter_priority"
                           value="<?php echo esc_attr($clem_settings['filter_priority']); ?>"
                           min="1" max="99999" class="small-text">
                    <p class="description"><?php echo esc_html__('Priority for the_content filter. Higher numbers run later. Default: 9999.', 'chekazoid-legal-entity-marks'); ?></p>
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="clem_accent_color"><?php echo esc_html__('Marker Color', 'chekazoid-legal-entity-marks'); ?></label>
                </th>
                <td>
                    <input type="color" id="clem_accent_color" name="clem_accent_color"
                           value="<?php echo esc_attr($clem_settings['accent_color']); ?>">
                    <p class="description"><?php echo esc_html__('Color of the footnote markers in the article.', 'chekazoid-legal-entity-marks'); ?></p>
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="clem_disclaimer_bg"><?php echo esc_html__('Disclosure Background', 'chekazoid-legal-entity-marks'); ?></label>
                </th>
                <td>
                    <input type="color" id="clem_disclaimer_bg" name="clem_disclaimer_bg"
                           value="<?php echo esc_attr($clem_settings['disclaimer_bg']); ?>">
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="clem_disclaimer_border"><?php echo esc_html__('Disclosure Border', 'chekazoid-legal-entity-marks'); ?></label>
                </th>
                <td>
                    <input type="color" id="clem_disclaimer_border" name="clem_disclaimer_border"
                           value="<?php echo esc_attr($clem_settings['disclaimer_border']); ?>">
                </td>
            </tr>

            <tr>
                <th scope="row">
                    <label for="clem_cron_interval"><?php echo esc_html__('Update Frequency', 'chekazoid-legal-entity-marks'); ?></label>
                </th>
                <td>
                    <select id="clem_cron_interval" name="clem_cron_interval">
                        <option value="daily" <?php selected($clem_settings['cron_interval'], 'daily'); ?>><?php echo esc_html__('Daily', 'chekazoid-legal-entity-marks'); ?></option>
                        <option value="twicedaily" <?php selected($clem_settings['cron_interval'], 'twicedaily'); ?>><?php echo esc_html__('Twice Daily', 'chekazoid-legal-entity-marks'); ?></option>
                        <option value="weekly" <?php selected($clem_settings['cron_interval'], 'weekly'); ?>><?php echo esc_html__('Weekly', 'chekazoid-legal-entity-marks'); ?></option>
                    </select>
                    <p class="description"><?php echo esc_html__('How often the plugin automatically checks for registry updates.', 'chekazoid-legal-entity-marks'); ?></p>
                </td>
            </tr>

            <tr>
                <th scope="row"><?php echo esc_html__('Scan on Publication', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="clem_auto_scan" value="1"
                               <?php checked($clem_settings['auto_scan_on_publish']); ?>>
                        <?php echo esc_html__('Automatically scan articles when they are published.', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php echo esc_html__('Editorial Marking Warning', 'chekazoid-legal-entity-marks'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="clem_editor_review_warning" value="1"
                               <?php checked($clem_settings['editor_review_warning']); ?>>
                        <?php echo esc_html__('Warn about unreviewed mentions when an editor saves an article.', 'chekazoid-legal-entity-marks'); ?>
                    </label>
                    <p class="description"><?php echo esc_html__('Includes drafts and tracked registries. Mentions already marked or explicitly dismissed do not trigger the warning.', 'chekazoid-legal-entity-marks'); ?></p>
                </td>
            </tr>
        </table>

        <?php submit_button(__('Save Settings', 'chekazoid-legal-entity-marks')); ?>
    </form>
</div>
