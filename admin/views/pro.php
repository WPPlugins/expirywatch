<?php
/**
 * What ExpiryWatch Pro adds. Shown only on ExpiryWatch's own screens.
 *
 * @package ExpiryWatch
 */

defined( 'ABSPATH' ) || exit;

$expirywatch_features = array(
	array( __( 'Recipients by role', 'expirywatch' ), __( 'Client, developer and admin lists per item, each with its own wording: the client gets "please approve renewal", the developer gets the technical notes.', 'expirywatch' ) ),
	array( __( 'Custom reminder schedules', 'expirywatch' ), __( 'Any set of days before and after expiry, per item or as the default.', 'expirywatch' ) ),
	array( __( 'Renewal history', 'expirywatch' ), __( 'Who renewed it, old and new date, a note, and a separate "verified working" tick.', 'expirywatch' ) ),
	array( __( 'Email health tests', 'expirywatch' ), __( 'A scheduled test send to a monitoring address you own, with failure and recovery alerts.', 'expirywatch' ) ),
	array( __( 'Form silence alerts', 'expirywatch' ), __( '"This form usually gets 20 entries a week and has had none in 5 days." For Gravity Forms, Fluent Forms, Formidable and more.', 'expirywatch' ) ),
	array( __( 'Download link checks', 'expirywatch' ), __( 'Know when an important PDF or whitepaper link stops working.', 'expirywatch' ) ),
	array( __( 'Client reports', 'expirywatch' ), __( 'Daily or weekly reports with your agency\'s logo and colours.', 'expirywatch' ) ),
	array( __( 'Slack, Discord and webhooks', 'expirywatch' ), __( 'More channels that do not depend on the site\'s email.', 'expirywatch' ) ),
	array( __( 'Heartbeat', 'expirywatch' ), __( 'Pings Healthchecks.io, Better Stack or Cronitor after each check run, so you hear when the whole server is down.', 'expirywatch' ) ),
	array( __( 'Export and import', 'expirywatch' ), __( 'Move an expiry register between client sites.', 'expirywatch' ) ),
);
?>
<div class="expirywatch-card expirywatch-card--wide">
	<h2><?php esc_html_e( 'ExpiryWatch Pro, for agencies (coming soon)', 'expirywatch' ); ?></h2>
	<p><?php esc_html_e( 'Everything in this free plugin is complete and unlimited. Pro will add the parts agencies need when they look after many client sites.', 'expirywatch' ); ?></p>
	<ul class="expirywatch-features">
		<?php foreach ( $expirywatch_features as [ $expirywatch_title, $expirywatch_text ] ) : ?>
			<li><strong><?php echo esc_html( $expirywatch_title ); ?>.</strong> <?php echo esc_html( $expirywatch_text ); ?></li>
		<?php endforeach; ?>
	</ul>
	<p><a href="https://expirywatch-landing.vercel.app/#pro" class="button button-primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'About ExpiryWatch Pro', 'expirywatch' ); ?></a></p>
</div>
