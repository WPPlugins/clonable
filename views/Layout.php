<?php

namespace Clonable\Views;

use Clonable\Controllers\Controller;
use Clonable\Enums\PageType;
use Clonable\Enums\Route;
use Clonable\Helpers\Html;
use Clonable\Helpers\Session;
use Clonable\MiddlewareHandler;
use Clonable\Objects\Notification;
use Clonable\Routes\Router;
use Clonable\Services\SupportChatService;
use Throwable;

class Layout {

	/* @var array $tabs */
	private $tabs;

	/* @var array $tabs */
	private $all_routes;

	/* @var string $menu_slug */
	private $menu_slug;

	private Route $default_route;

	/* @var MiddlewareHandler $middleware_handler */
	private $middleware_handler;

	/**
	 * Constructs the custom page layout and the routes for the plugin.
	 *
	 * @param string $menu_slug
	 * @param Router $router
	 */
	public function __construct($menu_slug, $router, $middleware_handler) {
		$this->menu_slug          = $menu_slug;
		$this->tabs               = $router->get_tabs();
		$this->all_routes         = $router->get_routes();
		$this->default_route      = $router->default_route();
		$this->middleware_handler = $middleware_handler;
	}

	/**
	 * The general render method of the entire page, for example: the tabs.
	 * Makes sure the correct render method gets invoked based on the current tab.
	 *
	 * @return void
	 */
	public function render() {
		// check user capabilities
		if (!current_user_can('manage_options')) {
			return;
		}

		if (isset($_GET)) {
			$get_data = $_GET;
			if (!empty($get_data['tab']) && array_key_exists($get_data['tab'], $this->all_routes)) {
				if ($this->middleware_handler->check_route($this->all_routes[$get_data['tab']])) {
					$current_route   = Route::tryFrom($get_data['tab']);
					$current_section = $get_data['section'] ?? null;
				}
			}
		}
		if (empty($current_route)) {
			$current_route   = $this->default_route;
			$current_section = null;
		}

		$menu_slug       = $this->menu_slug;
		$route           = $this->all_routes[$current_route->value];
		$controller_name = $route['controller'];

		/* @var Controller $controller */
		$controller = $controller_name::get_instance();

		if (isset($route) && $route['type'] === PageType::Tab) {
			?>
			<div class="wrap">
				<h1><?php echo esc_html(get_admin_page_title()); ?></h1>
				<?php $this->notices(); ?>
				<nav class="nav-tab-wrapper">
					<?php
					foreach ($this->tabs as $tab => $content) {
						$beta  = ($content['beta'] ?? false) ? '<span class="beta">[BETA]</span>' : '';
						$class = (($tab === $current_route->value) ? 'nav-tab-active' : '');
						$icon  = ($content['icon'] ?? null) ? '<span style="margin-left: 6px; margin-top: 2px" class="dashicons ' . $content['icon'] . '"></span>' : '';
						echo "<a href='?page=" . esc_attr($menu_slug) . '&tab=' . esc_attr($tab) . "' class='nav-tab " . esc_attr($class) . "'>" . esc_html($content['name']) . ' ' . $beta . ' ' . $icon . '</a>';
					}
					?>
				</nav>

				<div class="tab-content">
					<?php
					Html::include_css('clonable-global.css', CLONABLE_VERSION);
					$this->render_content($controller, $route, $current_section);
					?>
				</div>
			</div>
			<?php
		} else {
			// full page show doesn't show tabs (we'll assume that these do not have sections)
			$this->render_content($controller, $route, null);
		}
	}

	/**
	 * Handles the actual rendering of the view
	 *
	 * @param $controller Controller which controllers should render the view
	 * @param $current_route array just for showing a nicer error message
	 * @param string|null                                                    $current_section
	 *
	 * @return void invokes the controller view render method.
	 */
	private function render_content(Controller $controller, array $current_route, ?string $current_section) {
		try {
			$view = $controller->get_view();
			if ($view == null) {
				echo "No view was configured for '" . esc_html($current_route['name']) . "' tab<br/>";
			} else {
				if ($view instanceof SectionedViewInterface) {
					$view->attach_sections($current_route['sections']);
					$view->render($current_section);
				} else {
					$view->render();
				}
				Session::clear_validation_data();
			}
		} catch (Throwable $throwable) {
			echo esc_html($throwable->getMessage());
		}
	}

	/**
	 * Renders content into the WordPress admin footer
	 *
	 * @return void
	 */
	public function render_footer() {
		?>
			<div class="tip">
				<p style="color: #ff541e">
					Need any help with the plugin? Try out our
					<a target="_blank" href="https://kb.clonable.net/introduction/setup/platforms/wordpress">knowledgebase</a>
					or view our
					<a target="_blank" href="https://www.youtube.com/@clonable">YouTube channel.</a>
				</p>
				<?php
				try {
					SupportChatService::render_button();
				} catch (Throwable $throwable) {
					error_log("[Clonable] Error rendering support chat button: {$throwable->getMessage()}");
				}
				?>
			</div>
		<?php
	}

	public function notices() {
		foreach (Notification::retrieve() as $notification) {
			$type = $notification['type'];
			echo "<div class=\"notice notice-$type is-dismissible\"><p>";
			echo $notification['content'];
			echo '</p></div>';
		}
	}
}
