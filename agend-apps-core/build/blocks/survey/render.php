<?php
/**
 * Visitor survey placement.
 *
 * @var array $attributes
 * @package Agend_Apps_Core
 */
echo agend_apps_records_render_block( 'survey', $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the survey renderer.
