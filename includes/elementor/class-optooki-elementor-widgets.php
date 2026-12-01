<?php
/**
 * Elementor widgets: "Manage cookies" button and cookie list.
 *
 * Loaded only once Elementor has loaded its own classes.
 *
 * @package Optooki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Button that opens the cookie preferences.
 */
class Optooki_Elementor_Button extends \Elementor\Widget_Base {

	/** @return string */
	public function get_name() {
		return 'optooki-preferences';
	}

	/** @return string */
	public function get_title() {
		return __( 'Manage cookies button', 'optooki' );
	}

	/** @return string */
	public function get_icon() {
		return 'eicon-button';
	}

	/** @return string[] */
	public function get_categories() {
		return array( 'optooki', 'general' );
	}

	/** @return string[] */
	public function get_keywords() {
		return array( 'cookies', 'consent', 'gdpr', 'optooki' );
	}

	/**
	 * Controls of the widget.
	 */
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Button', 'optooki' ) ) );
		$this->add_control(
			'label',
			array(
				'label'       => __( 'Label', 'optooki' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => __( 'Manage cookies', 'optooki' ),
				'label_block' => true,
			)
		);
		$this->add_responsive_control(
			'align',
			array(
				'label'     => __( 'Alignment', 'optooki' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => array(
					'left'   => array( 'title' => __( 'Left', 'optooki' ), 'icon' => 'eicon-text-align-left' ),
					'center' => array( 'title' => __( 'Center', 'optooki' ), 'icon' => 'eicon-text-align-center' ),
					'right'  => array( 'title' => __( 'Right', 'optooki' ), 'icon' => 'eicon-text-align-right' ),
				),
				'selectors' => array( '{{WRAPPER}}' => 'text-align: {{VALUE}};' ),
			)
		);
		$this->end_controls_section();

		$this->start_controls_section(
			'style',
			array(
				'label' => __( 'Button', 'optooki' ),
				'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
			)
		);
		$this->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => 'typography',
				'selector' => '{{WRAPPER}} .optooki-preferences',
			)
		);
		$this->add_control(
			'color',
			array(
				'label'     => __( 'Text color', 'optooki' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}} .optooki-preferences' => 'color: {{VALUE}};' ),
			)
		);
		$this->add_control(
			'background',
			array(
				'label'     => __( 'Background color', 'optooki' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array( '{{WRAPPER}} .optooki-preferences' => 'background-color: {{VALUE}};' ),
			)
		);
		$this->add_responsive_control(
			'padding',
			array(
				'label'      => __( 'Padding', 'optooki' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em' ),
				'selectors'  => array( '{{WRAPPER}} .optooki-preferences' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
			)
		);
		$this->add_control(
			'radius',
			array(
				'label'      => __( 'Border radius', 'optooki' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px' ),
				'range'      => array( 'px' => array( 'min' => 0, 'max' => 50 ) ),
				'selectors'  => array( '{{WRAPPER}} .optooki-preferences' => 'border-radius: {{SIZE}}{{UNIT}};' ),
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Front end, and preview in the editor (the click does nothing there).
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		echo Optooki_Shortcodes::preferences_button( array( 'label' => (string) ( $settings['label'] ?? '' ), 'class' => 'elementor-button' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the shortcode.
	}
}

/**
 * Table of the cookies, filled by the banner.
 */
class Optooki_Elementor_Cookie_List extends \Elementor\Widget_Base {

	/** @return string */
	public function get_name() {
		return 'optooki-cookie-list';
	}

	/** @return string */
	public function get_title() {
		return __( 'Cookie list', 'optooki' );
	}

	/** @return string */
	public function get_icon() {
		return 'eicon-table';
	}

	/** @return string[] */
	public function get_categories() {
		return array( 'optooki', 'general' );
	}

	/** @return string[] */
	public function get_keywords() {
		return array( 'cookies', 'cookie policy', 'gdpr', 'optooki' );
	}

	/**
	 * No setting: the content comes from the Optooki dashboard.
	 */
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Cookie list', 'optooki' ) ) );
		$this->add_control(
			'note',
			array(
				'type' => \Elementor\Controls_Manager::RAW_HTML,
				'raw'  => esc_html__( 'On the site, the banner fills this place with the table of cookies, in the visitor\'s language. The services come from your Optooki dashboard.', 'optooki' ),
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Front end; in the editor, a preview of the declared services.
	 */
	protected function render() {
		if ( class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo Optooki_Blocks::editor_preview(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where built.
			return;
		}
		echo Optooki_Shortcodes::cookie_list(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
	}
}
