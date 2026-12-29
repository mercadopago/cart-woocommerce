<?php

/**
 * @var string $title
 * @var string $step_one_text
 * @var string $step_two_text_one
 * @var string $step_two_text_two
 * @var string $step_two_text_highlight_one
 * @var string $step_two_text_highlight_two
 * @var string $step_three_text
 * @var string $observation_one
 * @var string $observation_two
 * @var string $button_about_pix
 * @var string $observation_three
 * @var string $link_title_one
 * @var string $link_url_one
 * @var string $link_url_two
 *
 * @see \MercadoPago\Woocommerce\Gateways\PixGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

?>

<div>
    <h3 class="mp_subtitle_body">
        <?php echo esc_html($title) ?>
    </h3>

    <ul class="mp-row-flex">
        <li class="mp-col-md-3 mp-pb-10">
            <p class="mp-number-checkout-body">1</p>
            <p class="mp-text-steps mp-px-20">
                <?php echo esc_html($step_one_text) ?>
            </p>
        </li>

        <li class="mp-col-md-3 mp-pb-10">
            <p class="mp-number-checkout-body">2</p>
            <p class="mp-text-steps mp-px-20">
                <?php echo wp_kses_post($step_two_text) ?>
            </p>
        </li>

        <li class="mp-col-md-3 mp-pb-10">
            <p class="mp-number-checkout-body">3</p>
            <p class="mp-text-steps mp-px-20">
                <?php echo esc_html($step_three_text) ?>
            </p>
        </li>
    </ul>

    <div class="mp-col-md-12 mp-division-line-steps">
        <p class="mp-text-observation mp-gray-text">
            <?php echo esc_html($observation_one) ?>
            <br/>
            <?php echo esc_html($observation_two) ?>
        </p>
    </div>

    <div class="mp-col-md-12">
        <a href=<?php echo esc_html($link_url_one) ?> target="_blank" class="components-button is-secondary mp-secondary-button"><?php echo esc_html($button_about_pix) ?></a>
    </div>

    <div class="mp-col-md-12 mp-pb-10">
        <p class="mp-text-observation mp-gray-text">
            <?php echo esc_html($observation_three) ?>
            <a href=<?php echo esc_html($link_url_two) ?> target="_blank" class="mp-settings-blue-text"><?php echo esc_html($link_title_one) ?></a>
        </p>
    </div>

</div>
