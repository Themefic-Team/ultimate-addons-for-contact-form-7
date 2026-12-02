<?php
/**
 * Pro upsell touchpoints for the free plugin.
 *
 * Everything in this file is informational only: it shows which features are
 * part of Ultra Addons for Contact Form 7 Pro and links to the Pro website.
 * No feature is locked, disabled or trial-limited here (WordPress.org plugin
 * guideline #5), nothing is loaded from a remote server (guideline #7) and
 * everything is shown only inside the plugin's own screens (guideline #11).
 *
 * All output is skipped as soon as the Pro plugin is active, because Pro
 * renders its own real settings in the same places.
 *
 * @package Ultra_Addons_CF7
 * @since 3.5.61
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'UACF7_Pro_Upsell' ) ) {

	class UACF7_Pro_Upsell {

		/**
		 * Pricing page used by every "Explore Now" / "Explore Pro" button.
		 */
		const PRICING_URL = 'https://cf7addons.com/pricing/';

		/**
		 * Pro plugin basename (used to detect "installed but not activated").
		 */
		const PRO_PLUGIN_FILE = 'ultimate-addons-for-contact-form-7-pro/ultimate-addons-for-contact-form-7-pro.php';

		/**
		 * Card states.
		 */
		const STATE_NOT_INSTALLED    = 'not_installed';
		const STATE_PLUGIN_INACTIVE  = 'plugin_inactive';
		const STATE_LICENSE_INACTIVE = 'license_inactive';
		const STATE_ADDON_DISABLED   = 'addon_disabled';
		const STATE_ACTIVE           = 'active';

		/**
		 * @var UACF7_Pro_Upsell|null
		 */
		private static $instance = null;

		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		private function __construct() {
			if ( ! is_admin() ) {
				return;
			}

			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ), 20 );

			// All Addons page: "Pro" filter tab (cards are injected by UACF7_Settings::uacf7_addons_page()).
			add_filter( 'uacf7_addons_filter_tabs', array( $this, 'add_pro_filter_tab' ), 5 );

			// CF7 editor "Addons for CF7 Options" metabox: Pro feature notice at the end of each tab.
			add_filter( 'uacf7_post_meta_options', array( $this, 'append_metabox_pro_notices' ), 999, 2 );

			// Tag generator popups: plain "(Pro)" hints instead of locked fields.
			add_filter( 'uacf7_column_tag_generator_extra_fields', array( $this, 'column_tag_generator_hint' ), 5, 3 );
			add_action( 'uacf7_country_dropdown_tag_generator_fields', array( $this, 'country_dropdown_tag_generator_hint' ), 5, 3 );
			add_action( 'uacf7_product_dropdown_tag_generator_fields', array( $this, 'product_dropdown_tag_generator_hint' ), 5, 3 );
			add_action( 'uacf7_star_rating_tag_generator_fields', array( $this, 'star_rating_tag_generator_hint' ), 5, 3 );
		}

		/*
		|--------------------------------------------------------------------------
		| Helpers
		|--------------------------------------------------------------------------
		*/

		/**
		 * Is the Pro plugin loaded?
		 *
		 * @return bool
		 */
		public static function is_pro_active() {
			return class_exists( 'Ultimate_Addons_CF7_PRO' );
		}

		/**
		 * Should the upsell UI be rendered for the current request?
		 *
		 * @return bool
		 */
		public static function should_display() {
			return ! self::is_pro_active() && current_user_can( 'manage_options' );
		}

		/**
		 * Where a Pro feature stands on this site.
		 *
		 * - not_installed:    Pro plugin is not on the site.
		 * - plugin_inactive:  Pro plugin files exist but the plugin is not activated.
		 * - license_inactive: Pro is active but its license is not activated.
		 * - addon_disabled:   Pro is active and licensed, but this Pro addon is turned off.
		 * - active:           the Pro addon is on; Pro renders its real fields.
		 *
		 * @param string $addon_id Pro addon option key, e.g. uacf7_enable_star_rating_pro.
		 * @return string One of the STATE_* constants.
		 */
		public static function pro_state( $addon_id = '' ) {
			if ( ! self::is_pro_active() ) {
				return file_exists( WP_PLUGIN_DIR . '/' . self::PRO_PLUGIN_FILE ) ? self::STATE_PLUGIN_INACTIVE : self::STATE_NOT_INSTALLED;
			}

			static $licensed = null;
			if ( null === $licensed ) {
				$licensed = false != apply_filters( 'uacf7_checked_license_status', '' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- the Pro filter returns false or a response object.
			}
			if ( ! $licensed ) {
				return self::STATE_LICENSE_INACTIVE;
			}

			if ( '' === $addon_id ) {
				return self::STATE_ACTIVE;
			}

			$option = get_option( 'uacf7_settings', array() );
			return empty( $option[ $addon_id ] ) ? self::STATE_ADDON_DISABLED : self::STATE_ACTIVE;
		}

		/**
		 * Show a Pro card for this addon in the CF7 editor (metabox / tag generator)?
		 * True in every state except "active" (then Pro shows the real fields).
		 *
		 * @param string $addon_id
		 * @return bool
		 */
		public static function can_show_card( $addon_id ) {
			return current_user_can( 'manage_options' ) && self::STATE_ACTIVE !== self::pro_state( $addon_id );
		}

		/**
		 * Label of a Pro addon from the catalog.
		 *
		 * @param string $addon_id
		 * @return string
		 */
		public static function addon_label( $addon_id ) {
			foreach ( self::pro_addons() as $addon ) {
				if ( $addon['id'] === $addon_id ) {
					return $addon['label'];
				}
			}
			return '';
		}

		/**
		 * Build a tracked link to the Pro website.
		 *
		 * @param string $medium  Touchpoint identifier (utm_medium).
		 * @param string $content Optional addon identifier (utm_content).
		 * @param string $url     Destination, defaults to the pricing page.
		 * @return string Escaped URL.
		 */
		public static function pro_url( $medium, $content = '', $url = self::PRICING_URL ) {
			$params = array( 'utm_medium' => $medium );
			if ( '' !== $content ) {
				$params['utm_content'] = $content;
			}
			return uacf7_utm_generator( $url, $params );
		}

		/**
		 * Catalog of the Pro addons (mirrors the Pro plugin's addon list).
		 * Images are bundled locally in assets/admin/images/addons/.
		 *
		 * @return array[]
		 */
		public static function pro_addons() {
			$addons = array(
				// General addons.
				array(
					'id'                 => 'uacf7_enable_redirection_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Redirection Pro (Conditional Redirect + Whatsapp Integration)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Redirect users to different webpages based on specific conditions. Supports CF7 fields tag and Whatsapp data transfer.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Conditional-Redirect2x.png',
					'demo_link'          => 'https://cf7addons.com/preview/conditional-redirect-for-contact-form-7/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/conditional-redirect-for-contact-form-7/',
				),
				array(
					'id'                 => 'uacf7_enable_conditional_field_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Conditional Field (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Advanced Conditional Logic for elements like Range Slider, Star Rating, Country Dropdown, and IP Geolocation.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Conditional-Field2x.png',
					'demo_link'          => 'https://cf7addons.com/preview/conditional-field-pro/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-conditional-fields-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_field_column_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Column - Custom Width', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Set form columns at custom / desired widths, like creating a form with columns of 12%, 27%, and 61% widths.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Custom-Column-Width2x.png',
					'demo_link'          => 'https://cf7addons.com/preview/custom-columns-grid-layout/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/custom-columns-for-contact-form-7/',
				),
				array(
					'id'                 => 'uacf7_enable_uacf7style_global',
					'section'            => 'general_addons',
					'label'              => __( 'Form Styler (Global)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Style all your forms from one place without any CSS code.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Global-Form-Styler.png',
					'demo_link'          => 'https://cf7addons.com/preview/global-form-styler/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/global-form-styler-for-contact-form-7/',
				),
				array(
					'id'                 => 'uacf7_enable_multistep_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Multi-step Form (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Choose from premium templates for multi-step forms, automatically generating pre-designed forms.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Multi-Step-Form-Pro-Skins.png',
					'demo_link'          => 'https://cf7addons.com/preview/contact-form-7-multi-step-forms/pro/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-multi-step-form-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_booking_form',
					'section'            => 'general_addons',
					'label'              => __( 'Booking/Appointment (Legacy)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Create a booking or appointment form using Contact Form 7, including calendar and time options, with payment support.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Booking-or-Appointment-Form2x.png',
					'demo_link'          => 'https://cf7addons.com/preview/contact-form-7-booking-form/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-booking-form/',
				),
				array(
					'id'                 => 'uacf7_enable_drag_and_drop_file_upload',
					'section'            => 'general_addons',
					'label'              => __( 'Drag & Drop Multiple File Uploads', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'The Drag & Drop File Upload addon brings a smooth and modern way for users to upload multiple files directly through your Contact Form 7 form.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'drag-and-drop.png',
					'demo_link'          => 'https://cf7addons.com/preview/drag-and-drop-multiple-file-upload/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/drag-and-drop-file/',
				),
				array(
					'id'                 => 'uacf7_enable_post_submission',
					'section'            => 'general_addons',
					'label'              => __( 'Frontend Post Submission', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Automatically publish submitted forms as new posts and display them on the front end, with custom field support.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Frontend-Post-Submission.png',
					'demo_link'          => 'https://cf7addons.com/preview/contact-form-7-to-post-type/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-to-post-type/',
				),
				array(
					'id'                 => 'uacf7_enable_form_submission_preview_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Form Preview Submission', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Enable users to review and verify form data before final submission.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Frontend-Post-Submission.png',
					'demo_link'          => 'https://cf7addons.com/preview/form-preview-submission/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-preview-before-submit/',
				),
				array(
					'id'                 => 'uacf7_enable_save_and_continue_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Form Save & Continue', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Increase Form Completion Rates With Save and Resume.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Placeholder-Styling.png',
					'demo_link'          => 'https://cf7addons.com/preview/save-and-continue/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/save-and-continue/',
				),
				array(
					'id'                 => 'uacf7_enable_google_captcha_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Google reCAPTCHA', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Safeguard your forms from spam, bot submissions, and malicious activity.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'google-recaptcha.png',
					'demo_link'          => 'https://cf7addons.com/preview/google-recaptcha/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/google-recaptcha/',
				),
				array(
					'id'                 => 'uacf7_enable_google_sheet_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Google Sheets', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Connect Contact Form 7 with Google Sheets to save form data automatically and make data entry easier.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'google-spreadsheet.png',
					'demo_link'          => 'https://cf7addons.com/preview/google-sheet/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/google-sheet/',
				),
				array(
					'id'                 => 'uacf7_enable_slack_integration',
					'section'            => 'general_addons',
					'label'              => __( 'Slack Integration', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Connect Contact Form 7 with slack to get notifications.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Slack.png',
					'demo_link'          => 'https://cf7addons.com/preview/slack/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/pro-slack-integration/',
				),
				array(
					'id'                 => 'uacf7_enable_twilio_integration',
					'section'            => 'general_addons',
					'label'              => __( 'Twilio Integration', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Connect Contact Form 7 with Twilio to get notifications on your phone.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Twilio.png',
					'demo_link'          => 'https://cf7addons.com/preview/twilio/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/twilio-integration/',
				),
				array(
					'id'                 => 'uacf7_enable_prevent_duplicate_entries',
					'section'            => 'general_addons',
					'label'              => __( 'Prevent Duplicate Entries', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Prevent duplicate entries from being submitted.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'prevent-duplicate-entries.png',
					'demo_link'          => 'https://cf7addons.com/preview/prevent-duplicate-entries/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/prevent-duplicate-entries/',
				),
				array(
					'id'                 => 'uacf7_enable_mailchimp_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Mailchimp Pro', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Integrate Contact Form 7 with Mailchimp. Add submissions to Mailchimp lists automatically.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Connect-with-Mailchimp2x.png',
					'demo_link'          => 'https://cf7addons.com/preview/mailchimp-pro-for-contact-form-7/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/mailchimp-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_database_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Database Pro', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Respond to inquiries from the dashboard and export submission data. It is an advanced solution for form inquiries.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Save-to-Database.png',
					'demo_link'          => 'https://cf7addons.com/preview/best-contact-form-7-database-addon/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/database-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_mailwkeely_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Weekly Email Summary', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Email Summaries provide daily or weekly reports with the number of entries for each of your forms.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Save-to-Database.png',
					'demo_link'          => 'https://cf7addons.com/preview/weekly-email-summary/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/weekly-email-summary/',
				),
				array(
					'id'                 => 'uacf7_enable_pdf_generator_field_pro',
					'section'            => 'general_addons',
					'label'              => __( 'PDF Generate Pro', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Download Generate PDFs after form submission. There will be a download button to download the submitted form.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Send-PDF-Using-Contact-form-8.png',
					'demo_link'          => 'https://cf7addons.com/preview/pdf-generate-pro/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/pdf-generate-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_conversational_form',
					'section'            => 'general_addons',
					'label'              => __( 'Conversational Form', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Create interactive, engaging forms that mimic a conversational experience.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Conversational-Form.png',
					'demo_link'          => 'https://cf7addons.com/preview/conversational-form-for-contact-form-7/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/conversational-form-for-contact-form-7/',
				),
				array(
					'id'                 => 'uacf7_enable_webhook_pro',
					'section'            => 'general_addons',
					'label'              => __( 'Pabbly/Zapier (Webhook) Pro', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Transfer form data to third-party services like Pabbly or Zapier via webhooks. Supports conditional logic based on form fields.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Zapier-Webhook.png',
					'demo_link'          => 'https://cf7addons.com/preview/pabbly-zapier-webhook-pro/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-webhook-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_salesforce_integration',
					'section'            => 'general_addons',
					'label'              => __( 'Salesforce Integration', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Integrate with Salesforce to save form entries as leads and contacts.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Salesforce.png',
					'demo_link'          => 'https://cf7addons.com/preview/salesforce-integration/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/salesforce-integration/',
				),
				// Extra field addons.
				array(
					'id'                 => 'uacf7_enable_star_rating_pro',
					'section'            => 'extra_fields_addons',
					'label'              => __( 'Star Rating Field (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Choose from 5 built-in Star Rating styles, or use any Font Awesome icon for custom styles.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Star-Rating-Field-Pro.png',
					'demo_link'          => 'https://cf7addons.com/preview/star-rating-pro/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-star-rating-field-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_range_slider_pro',
					'section'            => 'extra_fields_addons',
					'label'              => __( 'Range Slider (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Choose from 3 premium pre-built Range Slider layouts for Contact Form 7.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Range-Slider-Pro.png',
					'demo_link'          => 'https://cf7addons.com/preview/range-slider-pro',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-range-slider-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_repeater_field',
					'section'            => 'extra_fields_addons',
					'label'              => __( 'Repeater Field', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Add a repeater field to Contact Form 7 to repeat various fields, like text, files, checkboxes, text-areas, etc., with mail tag support.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Repeater-Field.png',
					'demo_link'          => 'https://cf7addons.com/preview/repeater-field-for-contact-form-7/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/uacf7-repeatable-fields/',
				),
				array(
					'id'                 => 'uacf7_enable_ip_geo_fields',
					'section'            => 'extra_fields_addons',
					'label'              => __( 'IP Geo Fields (Autocomplete Country, City, State, Zip Fields)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Set up IP Geolocation-based Auto Completion for Country, City, State, Zip Fields.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'IP-Geolocation.png',
					'demo_link'          => 'https://cf7addons.com/preview/contact-form-7-autocomplete/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-autocomplete/',
				),
				array(
					'id'                 => 'uacf7_enable_spam_protection_pro',
					'section'            => 'extra_fields_addons',
					'label'              => __( 'Spam Protection (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'The pro features guarantee highly effective methods to prevent spam form submissions on your website, enhancing security and reliability.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'spam_protection.png',
					'demo_link'          => 'https://cf7addons.com/preview/spam-protection-pro/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/spam-protection-pro/',
				),
				// WooCommerce addons.
				array(
					'id'                 => 'uacf7_enable_product_dropdown_pro',
					'section'            => 'wooCommerce_integration',
					'label'              => __( 'WooCommerce Product Dropdown (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Add specific WooCommerce products as dropdowns based on Product ID, with options to connect to Cart/Checkout and show products based on categories or IDs.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'Woo-Categorized-Product.png',
					'demo_link'          => 'https://cf7addons.com/preview/woocommerce-product-dropdown/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-woocommerce-pro/',
				),
				array(
					'id'                 => 'uacf7_enable_product_auto_cart',
					'section'            => 'wooCommerce_integration',
					'label'              => __( 'WooCommerce Checkout', 'ultimate-addons-for-contact-form-7' ),
					'subtitle'           => __( 'Connect your form with WooCommerce. The user selects a product from the dropdown field, submits the form, and is then redirected to the WooCommerce Cart page with the product added to their cart.', 'ultimate-addons-for-contact-form-7' ),
					'image'              => 'WooCommerce-Checkout.png',
					'demo_link'          => 'https://cf7addons.com/preview/contact-form-7-woocommerce-checkout/',
					'documentation_link' => 'https://cf7addons.com/docs/pro-addons/contact-form-7-woocommerce-checkout/',
				),
			);

			/**
			 * Filter the list of Pro addons promoted in the free plugin.
			 *
			 * @param array[] $addons
			 */
			return apply_filters( 'uacf7_pro_addons_catalog', $addons );
		}

		/**
		 * Pro addon cards for the All Addons page, shaped like the regular
		 * addon option fields so UACF7_Settings can render them in the same grid.
		 *
		 * @return array[]
		 */
		public static function get_addon_cards() {
			if ( ! self::should_display() ) {
				return array();
			}

			$cards = array();
			foreach ( self::pro_addons() as $addon ) {
				$cards[] = array(
					'id'                 => $addon['id'],
					'type'               => 'pro_promo',
					'label'              => $addon['label'],
					'subtitle'           => $addon['subtitle'],
					'image_url'          => UACF7_URL . 'assets/admin/images/addons/' . $addon['image'],
					'demo_link'          => $addon['demo_link'],
					'documentation_link' => $addon['documentation_link'],
					'read_more_link'     => self::pro_url( 'all_addons_read_more', $addon['id'] ),
					'section'            => $addon['section'],
					'default'            => false,
					'uacf7_pro_promo'    => true,
				);
			}
			return $cards;
		}

		/*
		|--------------------------------------------------------------------------
		| Assets
		|--------------------------------------------------------------------------
		*/

		public function enqueue_assets( $hook ) {
			// Cards are also shown while Pro is active (addon turned off / license inactive),
			// so the small stylesheet loads for admins on these screens in every state.
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$is_addons_page = is_string( $hook ) && false !== strpos( $hook, 'uacf7_addons' );
			$is_cf7_screen  = is_string( $hook ) && false !== strpos( $hook, 'wpcf7' );

			if ( ! $is_addons_page && ! $is_cf7_screen ) {
				return;
			}

			wp_enqueue_style( 'uacf7-pro-upsell', UACF7_URL . 'assets/admin/css/uacf7-pro-upsell.css', array(), UACF7_VERSION );

			if ( $is_addons_page ) {
				wp_enqueue_script( 'uacf7-pro-upsell', UACF7_URL . 'assets/admin/js/uacf7-pro-upsell.js', array( 'jquery' ), UACF7_VERSION, true );
			}
		}

		/*
		|--------------------------------------------------------------------------
		| All Addons page
		|--------------------------------------------------------------------------
		*/

		/**
		 * Add a "Pro" filter tab. The existing filter script shows cards with
		 * `.addon-status.pro` for buttons that carry the `activete` class.
		 */
		public function add_pro_filter_tab( $tabs ) {
			if ( ! self::should_display() || isset( $tabs['pro'] ) ) {
				return $tabs;
			}

			$tabs['pro'] = array(
				'label' => __( 'Pro', 'ultimate-addons-for-contact-form-7' ),
				'class' => 'activete',
			);

			return $tabs;
		}

		/*
		|--------------------------------------------------------------------------
		| CF7 editor metabox
		|--------------------------------------------------------------------------
		*/

		/**
		 * Pro features per metabox tab (keyed by the section key each addon
		 * registers through `uacf7_post_meta_options`). Tabs without a related
		 * Pro feature are intentionally left out.
		 *
		 * @return array
		 */
		public static function metabox_features() {
			$features = array(
				'redirection'     => array(
					'addon'    => 'uacf7_enable_redirection_pro',
					'title'    => __( 'Redirection Pro', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Conditional redirect: send users to different pages based on their answers.', 'ultimate-addons-for-contact-form-7' ),
						__( 'WhatsApp integration: send submitted values directly to a WhatsApp chat.', 'ultimate-addons-for-contact-form-7' ),
						__( 'CF7 tag support: pass form field values to the redirect URL.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'conditional'     => array(
					'addon'    => 'uacf7_enable_conditional_field_pro',
					'title'    => __( 'Conditional Field (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Advanced conditions based on Range Slider, Star Rating and Country Dropdown fields.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Show or hide fields based on the visitor\'s IP geolocation.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'styler'          => array(
					'addon'    => 'uacf7_enable_uacf7style_global',
					'title'    => __( 'Form Styler (Global)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Style all your forms from one central panel, without any CSS code.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'placeholder'     => array(
					'addon'    => 'uacf7_enable_uacf7style_global',
					'title'    => __( 'Form Styler (Global)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Style placeholders and every other field of all your forms from one central panel.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'multistep'       => array(
					'addon'    => 'uacf7_enable_multistep_pro',
					'title'    => __( 'Multi-step Form (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Premium pre-designed skins for multi-step forms.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Custom next and previous button text for each step.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Step icons, images and descriptions in the progress bar.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Automatic scrolling between steps.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'mailchimp'       => array(
					'addon'    => 'uacf7_enable_mailchimp_pro',
					'title'    => __( 'Mailchimp Pro', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'GDPR consent / acceptance checkbox before subscribing.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Map form fields to custom Mailchimp audience fields.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'pdf_generator'   => array(
					'addon'    => 'uacf7_enable_pdf_generator_field_pro',
					'title'    => __( 'PDF Generate Pro', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Let visitors download a PDF of their submission right after submitting the form.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'range_slider'    => array(
					'addon'    => 'uacf7_enable_range_slider_pro',
					'title'    => __( 'Range Slider (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( '3 premium pre-built slider layouts.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Custom range label, separator and minimum / maximum labels.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'spam_protection' => array(
					'addon'    => 'uacf7_enable_spam_protection_pro',
					'title'    => __( 'Spam Protection (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Submission rate limits and cooldown timers to stop bots.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Block submissions from specific email addresses.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Google reCAPTCHA integration.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'Web_hook'        => array(
					'addon'    => 'uacf7_enable_webhook_pro',
					'title'    => __( 'Pabbly/Zapier (Webhook) Pro', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Conditional logic: send data only when your conditions match.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Custom payload and headers for Zapier, Pabbly, Make and any external API.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'telegram'        => array(
					'addon'    => 'uacf7_enable_slack_integration',
					'title'    => __( 'More notification channels in Pro', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Slack integration: get submission alerts in your Slack channels.', 'ultimate-addons-for-contact-form-7' ),
						__( 'Twilio integration: SMS and WhatsApp notifications on submission.', 'ultimate-addons-for-contact-form-7' ),
					),
				),
			);

			/**
			 * Filter the Pro feature notices shown in the CF7 editor metabox.
			 *
			 * @param array $features Keyed by metabox section key.
			 */
			return apply_filters( 'uacf7_pro_metabox_features', $features );
		}

		/**
		 * Append a display-only Pro notice to the end of each related metabox tab.
		 * The tab's own icon (from the metabox tab list) is reused in the card.
		 */
		public function append_metabox_pro_notices( $sections, $post_id ) {
			if ( ! current_user_can( 'manage_options' ) || ! is_array( $sections ) ) {
				return $sections;
			}

			$features = self::metabox_features();

			foreach ( $sections as $section_key => $section ) {
				if ( empty( $features[ $section_key ] ) || ! isset( $section['fields'] ) || ! is_array( $section['fields'] ) ) {
					continue;
				}

				// Pro addon is on: Pro shows its real fields, no card.
				if ( ! self::can_show_card( $features[ $section_key ]['addon'] ) ) {
					continue;
				}

				// While the Pro addon is not usable, Pro adds its options as locked (`is_pro`)
				// fields. Hide them and explain everything in one card at the bottom instead.
				$sections[ $section_key ]['fields'] = self::remove_locked_fields( $section['fields'] );

				$sections[ $section_key ]['fields']['uacf7_pro_notice'] = array(
					'id'       => 'uacf7_pro_notice',
					'type'     => 'callback',
					'function' => array( __CLASS__, 'render_metabox_notice' ),
					'argument' => array(
						'section' => $section_key,
						'icon'    => isset( $section['icon'] ) ? $section['icon'] : '',
					),
				);
			}

			return $sections;
		}

		/**
		 * Drop locked Pro fields (`is_pro` => true) and locked Pro choices inside
		 * select / image-select fields, so no disabled controls are shown.
		 *
		 * @param array $fields
		 * @return array
		 */
		public static function remove_locked_fields( $fields ) {
			foreach ( $fields as $key => $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				if ( ! empty( $field['is_pro'] ) ) {
					unset( $fields[ $key ] );
					continue;
				}

				if ( ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
					foreach ( $field['options'] as $opt_key => $opt ) {
						if ( is_array( $opt ) && ! empty( $opt['is_pro'] ) ) {
							unset( $fields[ $key ]['options'][ $opt_key ] );
						}
					}
				}
			}

			return $fields;
		}

		/**
		 * Render the Pro card for one metabox tab.
		 *
		 * @param array|string $args Section key, or array( 'section' => ..., 'icon' => ... ).
		 */
		public static function render_metabox_notice( $args ) {
			$section_key = is_array( $args ) ? ( isset( $args['section'] ) ? $args['section'] : '' ) : $args;
			$icon        = is_array( $args ) && ! empty( $args['icon'] ) ? $args['icon'] : 'fa-solid fa-circle-info';
			$features    = self::metabox_features();

			if ( empty( $features[ $section_key ] ) ) {
				return;
			}

			$notice = $features[ $section_key ];

			echo self::card_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped inside card_html().
				array(
					'title'    => $notice['title'],
					'features' => $notice['features'],
					'addon'    => $notice['addon'],
					'icon'     => $icon,
					'medium'   => 'metabox_' . strtolower( $section_key ),
					'variant'  => 'metabox',
				)
			);
		}

		/*
		|--------------------------------------------------------------------------
		| Shared Pro card
		|--------------------------------------------------------------------------
		*/

		/**
		 * Demo link of a catalog addon.
		 *
		 * @param string $addon_id
		 * @return string
		 */
		public static function demo_link( $addon_id ) {
			foreach ( self::pro_addons() as $addon ) {
				if ( $addon['id'] === $addon_id ) {
					return $addon['demo_link'];
				}
			}
			return '';
		}

		/**
		 * One card design for the CF7 editor metabox and the tag generator panels.
		 * Uses the plugin's own palette and Font Awesome icons; no form controls.
		 *
		 * @param array $args {
		 *     @type string   $title    Pro addon name.
		 *     @type string[] $features Pro-only options.
		 *     @type string   $addon    Catalog id (tracking + demo link).
		 *     @type string   $icon     Font Awesome classes.
		 *     @type string   $medium   utm_medium for the links.
		 *     @type string   $variant  'metabox' or 'tag-generator'.
		 * }
		 * @return string
		 */
		public static function card_html( $args ) {
			$args = wp_parse_args(
				$args,
				array(
					'title'    => '',
					'features' => array(),
					'addon'    => '',
					'icon'     => 'fa-solid fa-circle-info',
					'medium'   => 'pro_card',
					'variant'  => 'metabox',
					'state'    => '',
				)
			);

			$state = '' !== $args['state'] ? $args['state'] : self::pro_state( $args['addon'] );
			if ( self::STATE_ACTIVE === $state ) {
				return '';
			}

			$cta  = self::card_cta( $state, $args );
			$demo = self::demo_link( $args['addon'] );

			ob_start();
			?>
			<div class="uacf7-pro-card uacf7-pro-card--<?php echo esc_attr( $args['variant'] ); ?> uacf7-pro-card--<?php echo esc_attr( str_replace( '_', '-', $state ) ); ?>">
				<div class="uacf7-pro-card-head">
					<span class="uacf7-pro-card-icon" aria-hidden="true"><i class="<?php echo esc_attr( $args['icon'] ); ?>"></i></span>
					<div class="uacf7-pro-card-heading">
						<p class="uacf7-pro-card-title">
							<?php echo esc_html( $args['title'] ); ?>
							<span class="uacf7-pro-badge"><?php esc_html_e( 'Pro', 'ultimate-addons-for-contact-form-7' ); ?></span>
							<?php if ( '' !== $cta['status'] ) : ?>
								<span class="uacf7-pro-card-status"><?php echo esc_html( $cta['status'] ); ?></span>
							<?php endif; ?>
						</p>
						<p class="uacf7-pro-card-subtitle"><?php echo esc_html( $cta['subtitle'] ); ?></p>
					</div>
				</div>
				<ul class="uacf7-pro-card-list">
					<?php foreach ( (array) $args['features'] as $feature ) : ?>
						<li><i class="fa-solid fa-check" aria-hidden="true"></i><span><?php echo esc_html( $feature ); ?></span></li>
					<?php endforeach; ?>
				</ul>
				<div class="uacf7-pro-card-actions">
					<?php if ( '' !== $cta['url'] ) : ?>
						<a class="uacf7-pro-card-btn uacf7-pro-card-btn--primary" href="<?php echo esc_url( $cta['url'] ); ?>" target="_blank" rel="noopener noreferrer">
							<?php echo esc_html( $cta['label'] ); ?>
						</a>
					<?php endif; ?>
					<?php if ( $demo ) : ?>
						<a class="uacf7-pro-card-btn uacf7-pro-card-btn--outline" href="<?php echo esc_url( uacf7_utm_generator( $demo, array( 'utm_medium' => $args['medium'] . '_demo' ) ) ); ?>" target="_blank" rel="noopener noreferrer">
							<?php esc_html_e( 'View Demo', 'ultimate-addons-for-contact-form-7' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<?php
			return ob_get_clean();
		}

		/**
		 * Status pill, subtitle and main button for a card, by state.
		 * Buttons open in a new tab so unsaved form edits are never lost.
		 *
		 * @param string $state
		 * @param array  $args  card_html() arguments.
		 * @return array { status, subtitle, label, url }
		 */
		public static function card_cta( $state, $args ) {
			switch ( $state ) {
				case self::STATE_PLUGIN_INACTIVE:
					$url = current_user_can( 'activate_plugin', self::PRO_PLUGIN_FILE )
						? wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( self::PRO_PLUGIN_FILE ) ), 'activate-plugin_' . self::PRO_PLUGIN_FILE )
						: self_admin_url( 'plugins.php' );
					return array(
						'status'   => __( 'Not activated', 'ultimate-addons-for-contact-form-7' ),
						'subtitle' => __( 'Ultra Addons for Contact Form 7 Pro is installed but not activated. Activate it to use these options.', 'ultimate-addons-for-contact-form-7' ),
						'label'    => __( 'Activate Pro', 'ultimate-addons-for-contact-form-7' ),
						'url'      => $url,
					);

				case self::STATE_LICENSE_INACTIVE:
					return array(
						'status'   => __( 'License inactive', 'ultimate-addons-for-contact-form-7' ),
						'subtitle' => __( 'Pro is installed. Activate your Pro license to use these options.', 'ultimate-addons-for-contact-form-7' ),
						'label'    => __( 'Activate License', 'ultimate-addons-for-contact-form-7' ),
						'url'      => admin_url( 'admin.php?page=uacf7_license_info' ),
					);

				case self::STATE_ADDON_DISABLED:
					$label = self::addon_label( $args['addon'] );
					return array(
						'status'   => __( 'Installed · Not enabled', 'ultimate-addons-for-contact-form-7' ),
						'subtitle' => sprintf(
							/* translators: %s: Pro addon name. */
							__( 'This Pro feature is installed. Turn on "%s" from UACF7 Addons to use these options.', 'ultimate-addons-for-contact-form-7' ),
							'' !== $label ? $label : $args['title']
						),
						'label'    => __( 'Enable in UACF7 Addons', 'ultimate-addons-for-contact-form-7' ),
						'url'      => add_query_arg( 'uacf7_focus', rawurlencode( $args['addon'] ), admin_url( 'admin.php?page=uacf7_addons' ) ),
					);

				default:
					return array(
						'status'   => '',
						'subtitle' => __( 'These options are available in the Pro version.', 'ultimate-addons-for-contact-form-7' ),
						'label'    => __( 'Explore Pro', 'ultimate-addons-for-contact-form-7' ),
						'url'      => self::pro_url( $args['medium'], $args['addon'] ),
					);
			}
		}

		/*
		|--------------------------------------------------------------------------
		| Tag generator cards
		|--------------------------------------------------------------------------
		*/

		/**
		 * Pro-only options per tag generator panel (taken from the Pro plugin's own fields).
		 *
		 * @return array
		 */
		public static function tag_generator_features() {
			$panels = array(
				'column'           => array(
					'addon'    => 'uacf7_enable_field_column_pro',
					'icon'     => 'fa-solid fa-table-columns',
					'title'    => __( 'Column - Custom Width', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Custom column widths in percent, e.g. 12%, 27% and 61%', 'ultimate-addons-for-contact-form-7' ),
						__( 'Add as many columns to a row as you need with "+ Add Column"', 'ultimate-addons-for-contact-form-7' ),
						__( 'Insert the custom-width row tag with one click', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'range_slider'     => array(
					'addon'    => 'uacf7_enable_range_slider_pro',
					'icon'     => 'fa-solid fa-sliders',
					'title'    => __( 'Range Slider (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Range Slider Style: 3 premium pre-built layouts', 'ultimate-addons-for-contact-form-7' ),
						__( 'Range Label', 'ultimate-addons-for-contact-form-7' ),
						__( 'Range Separator', 'ultimate-addons-for-contact-form-7' ),
						__( 'Minimum Label and Maximum Label', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'country_dropdown' => array(
					'addon'    => 'uacf7_enable_ip_geo_fields',
					'icon'     => 'fa-solid fa-earth-americas',
					'title'    => __( 'IP Geo Fields', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Auto complete: detect the visitor\'s country from their IP address', 'ultimate-addons-for-contact-form-7' ),
						__( 'Dynamic selection: populate Countries, States and Cities', 'ultimate-addons-for-contact-form-7' ),
						__( 'Show specific countries only', 'ultimate-addons-for-contact-form-7' ),
						__( 'Default country', 'ultimate-addons-for-contact-form-7' ),
						__( 'City, State and Zip Code fields with auto-generation', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'product_dropdown' => array(
					'addon'    => 'uacf7_enable_product_dropdown_pro',
					'icon'     => 'fa-solid fa-cart-shopping',
					'title'    => __( 'WooCommerce Product Dropdown (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Multiple product selection', 'ultimate-addons-for-contact-form-7' ),
						__( 'Display the total price of selected products', 'ultimate-addons-for-contact-form-7' ),
						__( 'Show products by Product ID, Category or Tag', 'ultimate-addons-for-contact-form-7' ),
						__( 'Product order: by date, ascending or descending', 'ultimate-addons-for-contact-form-7' ),
						__( 'Layout styles, including a grid view with thumbnails', 'ultimate-addons-for-contact-form-7' ),
					),
				),
				'star_rating'      => array(
					'addon'    => 'uacf7_enable_star_rating_pro',
					'icon'     => 'fa-solid fa-star',
					'title'    => __( 'Star Rating Field (Pro)', 'ultimate-addons-for-contact-form-7' ),
					'features' => array(
						__( 'Star Rating Style: 5 built-in rating styles', 'ultimate-addons-for-contact-form-7' ),
						__( 'Icon Class: use any Font Awesome icon as the rating icon', 'ultimate-addons-for-contact-form-7' ),
					),
				),
			);

			/**
			 * Filter the Pro options listed in the tag generator panels.
			 *
			 * @param array $panels
			 */
			return apply_filters( 'uacf7_pro_tag_generator_features', $panels );
		}

		/**
		 * Card markup for one tag generator panel, or '' when nothing should show.
		 * CSS keeps it at the bottom of the panel's field list.
		 *
		 * @param string $panel Key of tag_generator_features().
		 * @return string
		 */
		public static function tag_generator_card( $panel ) {
			$panels = self::tag_generator_features();
			if ( empty( $panels[ $panel ] ) || ! self::can_show_card( $panels[ $panel ]['addon'] ) ) {
				return '';
			}

			return self::card_html(
				array(
					'title'    => $panels[ $panel ]['title'],
					'features' => $panels[ $panel ]['features'],
					'addon'    => $panels[ $panel ]['addon'],
					'icon'     => $panels[ $panel ]['icon'],
					'medium'   => 'tag_generator',
					'variant'  => 'tag-generator',
				)
			);
		}

		public function column_tag_generator_hint( $html, $contact_form = null, $options = array() ) {
			return $html . self::tag_generator_card( 'column' );
		}

		public function country_dropdown_tag_generator_hint( $tgg = null, $contact_form = null, $args = array() ) {
			echo wp_kses_post( self::tag_generator_card( 'country_dropdown' ) );
		}

		public function product_dropdown_tag_generator_hint( $tgg = null, $contact_form = null, $options = array() ) {
			echo wp_kses_post( self::tag_generator_card( 'product_dropdown' ) );
		}

		public function star_rating_tag_generator_hint( $tgg = null, $contact_form = null, $options = array() ) {
			echo wp_kses_post( self::tag_generator_card( 'star_rating' ) );
		}
	}

	UACF7_Pro_Upsell::instance();
}

if ( ! function_exists( 'uacf7_pro_template_message' ) ) {
	/**
	 * Text placed in the form editor when a Pro-only AI form template is
	 * chosen without the Pro plugin. Plain text, because it goes into the
	 * CF7 form template textarea.
	 *
	 * @param string $addon_name Name of the Pro addon the template needs.
	 * @return string
	 */
	function uacf7_pro_template_message( $addon_name ) {
		return esc_html(
			sprintf(
				/* translators: 1: Pro addon name, 2: Pro website URL. */
				__( 'This form template uses the "%1$s" addon, which is available in Ultra Addons for Contact Form 7 Pro. Learn more: %2$s', 'ultimate-addons-for-contact-form-7' ),
				$addon_name,
				'https://cf7addons.com/pricing/'
			)
		);
	}
}
