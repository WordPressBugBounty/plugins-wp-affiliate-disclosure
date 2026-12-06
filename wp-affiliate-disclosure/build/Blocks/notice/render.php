<?php
defined( 'ABSPATH' ) || exit;

/**
 * Server-side render callback for affiliate-disclosure/notice block.
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Inner content.
 * @var WP_Block $block      Block object.
 */
echo \WPADC\Blocks\NoticeRenderer::render( $attributes, $content, $block ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped — NoticeRenderer sanitizes.
