<?php

namespace Drupal\oit\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Component\Utility\Xss;
use Drupal\node\NodeInterface;
use Drupal\oit\Plugin\Domain;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Hook implementations for form alterations.
 */
class FormHooks {

  use StringTranslationTrait;

  /**
   * Constructs a new FormHooks object.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $pageCacheKillSwitch
   *   The page cache kill switch.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\oit\Plugin\Domain $domain
   *   The OIT domain service.
   * @param \Drupal\Core\Extension\ExtensionPathResolver $extensionPathResolver
   *   The extension path resolver.
   */
  public function __construct(
    protected RouteMatchInterface $routeMatch,
    protected AccountProxyInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
    protected RequestStack $requestStack,
    protected MessengerInterface $messenger,
    protected KillSwitch $pageCacheKillSwitch,
    protected LoggerChannelFactoryInterface $loggerFactory,
    #[Autowire(service: 'oit.domain')]
    protected Domain $domain,
    #[Autowire(service: 'extension.path.resolver')]
    protected ExtensionPathResolver $extensionPathResolver,
  ) {}

  /**
   * Implements hook_form_alter().
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {

    if (array_key_exists('#webform_id', $form)) {
      // Get node id current webform is on.
      $node = $this->routeMatch->getParameter('node');
      if ($node != NULL) {

        $node_id = is_string($node) ? 0 : $node->id();
        $current_user = $this->currentUser;
        $roles = $current_user->getRoles();

        if ($node_id && in_array('administrator', $roles)) {
          $webform_id = $form['#webform_id'];
          $config = $this->configFactory->get('webform.webform.' . $webform_id);
          $webform_roles = $config->get('access.create.roles');
          if (!is_array($webform_roles)) {
            $webform_roles = [];
          }

          $anonymous_set = FALSE;
          foreach ($webform_roles as $webform_role) {
            if ($webform_role == 'anonymous') {
              $anonymous_set = TRUE;
            }
          }

          if ($anonymous_set) {
            $captcha_config = $this->configFactory->get('captcha.captcha_point.webform_add_' . $node_id)->isNew();

            if ($captcha_config) {
              $button_text = $this->t('Add captcha to form');
              $form['#prefix'] = Xss::filter("<ul class='no-list-style'><li class='red'><a href='/admin/config/people/captcha/captcha-points/add?destination=node/$node_id&webform_id=$node_id' class='button icon'>⬇️ $button_text</a></li></ul>");
            }
            else {
              $button_text = $this->t('Remove captcha from form');
              $form['#prefix'] = Xss::filter("<ul class='no-list-style'><li class='red'><a href='/admin/config/people/captcha/captcha-points/webform_add_$node_id/delete?destination=node/$node_id' class='button icon'>🔥 $button_text</a></li></ul>");
            }

          }
        }
      }
    }

    // Show a deployment window warning on webform nodes and entities.
    $this->securityWindowWarning($form, $form_id);

    // admin/config/people/captcha/captcha-points/add
    // Set defaults if 'webform_id' is in query string.
    if ($form_id == 'captcha_point_add_form') {
      // Get 'webform_id' from query string.
      $request = $this->requestStack->getCurrentRequest();
      $defaults = $this->captchaPointDefaults($request->query->get('webform_id'));

      if ($defaults === NULL) {
        return;
      }

      $form['label']['#default_value'] = $defaults['label'];
      $form['formId']['#default_value'] = $defaults['formId'];
    }

    if ($form_id == "taxonomy_term_service_dashboard_category_form") {
      $form['actions']['submit']['#submit'][] = [self::class, 'dashboardCategoryAddSubmit'];
      $form['actions']['overview']['#submit'][] = [self::class, 'dashboardCategoryAddSubmit'];
    }

    if ($form_id == "taxonomy_term_service_dashboard_category_delete_form") {
      $form['actions']['submit']['#submit'][] = [self::class, 'dashboardCategoryDeleteSubmit'];
    }

    if ($form_id == 'node_news_form' || $form_id == 'node_news_edit_form' ||
    $form_id == 'node_service_alert_form' || $form_id == 'node_service_alert_edit_form'
    ) {
      $form['actions']['submit']['#suffix'] = '<div class="loading-message">' . $this->t('The page is loading, do not submit. Reload if necessary.') . '</div>';
      $form['#attached']['library'][] = 'oit/loading';
    }

    // GP blank body for editing news, tutorial, or page.
    if ($form_id == 'node_news_edit_form' || $form_id == 'node_tutorial_edit_form' || $form_id == 'node_page_edit_form') {
      // Add validation function.
      $form['#validate'][] = [self::class, 'gpBodyValidate'];
    }

    // Set to oit domain on oit site when viewing the content.
    $domain = $this->domain->getDomain();

    if ($domain == 'oit') {
      self::setDomainDefaults($form, 'oit', 'oit_colorado_edu');
    }

    if ($form_id == "views_form_content_page_1") {
      if ($domain == 'oit') {
        // Get user roles.
        $roles = $this->currentUser->getRoles();
        if (in_array('oda_super_editors', $roles) || in_array('oda_editors', $roles)) {
          $message = $this->t('You are logged into the OIT site and cannot edit content. Please log into the Data site to edit content.');
          $this->messenger->addMessage($message, 'warning');
          $form['#access'] = FALSE;
        }
      }
    }

    // Add spacemonkey to search.
    if ($form_id == 'search_form') {
      // Get query string.
      $query = $this->requestStack->getCurrentRequest()->query->all();
      if ($this->isSpaceMonkey($query['keys'] ?? NULL)) {
        $form['#attached']['library'][] = 'oit/spacemonkey';
      }
    }

    switch ($form_id) {
      case "node_service_alert_form":
      case "node_service_alert_edit_form":
        $config = $this->configFactory->get('sympa.settings');
        $prod_email = $config->get('sympa_email_prod');

        if ($prod_email) {
          $form['#attached']['library'][] = 'oit/gin_sa';
        }
        // Group for page sub-type extra fields.
        $form['oit_sa_extras'] = [
          '#title' => $this->t('Service Alert Extras'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 1,
          '#weight' => 100,
        ];
        $form['field_access_control_2']['#group'] = 'oit_sa_extras';
        $form['field_sympa_send']['#group'] = 'options';
        // Death to comments.
        $form['comment_node_service_alert']['#access'] = FALSE;
        // Fill in empty body with template.
        if (($form['body']['widget'][0]['#default_value'] ?? NULL) == NULL) {
          $form['body']['widget'][0]['#default_value'] = '<h2>Impact</h2><p></p>
            <h2>Scope</h2><p></p>
            <h2>Affected Services</h2><p></p>
            <h2>Affected Buildings</h2><p></p>
            <h2>For More Information</h2><p></p>
            <h2>Additional Information from Vendor</h2><p></p>
            <h2>Additional Information from UIS</h2><p></p>';
        }
        break;

      case "search_block_form":
        // Set search placeholder on oit.
        $domain = $this->domain->getDomain();
        if ($domain == 'oit') {
          $form['keys']['#attributes']['placeholder'] = $this->t('Search OIT');
        }
        $form['keys']['#attributes']['autocomplete'] = 'off';
        break;

      case "node_page_form":
      case "node_page_edit_form":
        // Group for page sub-type extra fields.
        $form['page_extras'] = [
          '#title' => $this->t('Page Extras'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 1,
          '#weight' => 100,
        ];
        $form['field_oit_category']['#group'] = 'page_extras';
        $form['field_access_control_2']['#group'] = 'page_extras';
        $form['field_show_child_links']['#group'] = 'page_extras';
        $form['upload']['#group'] = 'page_extras';

        // Private files.
        $form['protected_downloads'] = [
          '#title' => $this->t('Protected Downloads'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 0,
          '#weight' => 101,
        ];
        $form['field_dl_facstaff']['#group'] = 'protected_downloads';
        $form['field_dl_student']['#group'] = 'protected_downloads';
        $form['field_dl_authenticated']['#group'] = 'protected_downloads';
        // Group for service type.
        $form['type_service'] = [
          '#title' => $this->t('Service'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 0,
          '#weight' => 102,
        ];
        $form['taxonomy_vocabulary_11']['#group'] = 'type_service';
        $form['field_service_main_page']['#group'] = 'type_service';
        $form['field_services_related']['#group'] = 'type_service';
        $form['field_tut_comp_type_d7']['#group'] = 'type_service';
        $form['field_software_download_link']['#group'] = 'type_service';
        $request = $this->requestStack->getCurrentRequest();
        $request_type = $request->query->get("type");
        if (isset($request_type)) {
          // Show/hide fields that apply/don't apply to the service type.
          if ($request_type == "service") {
            $form['field_faq']['#access'] = FALSE;
            $form['field_faq_section_title']['#access'] = FALSE;
            $form['type_service']['#open'] = 1;
            $form['body']['widget'][0]['#default_value'] = '<h2>Features</h2><p>Features here.</p><h2>Related Policies</h2><p>Policies here</p><h2>Benefits</h2><p>Benefits here</p><h2>Cost</h2><p>Cost here</p><h2>Who can get it</h2><p>Who can get it here</p><h2>How to get it</h2><p>how to get it here</p><h2>Related Projects</h2><p>related projects here</p>';
            $form['field_oit_category']['widget']['#default_value'][] = 1039;
            $form['taxonomy_vocabulary_11']['widget']['#required'] = TRUE;
            $form['#title'] = $this->t('Create Service Page');
          }
          if ($request_type == "accessibility") {
            $form['field_oit_category']['widget']['#default_value'][] = 847;
            $form['type_service']['#access'] = FALSE;
          }
        }
        $form['#attached']['library'][] = 'oit/oit_clipboard';
        $form['#attached']['library'][] = 'webform/webform.element.choices';
        $form['#attached']['library'][] = 'oit/oit_node_page_form';
        self::attachChoicesTree($form, ['field_oit_category', 'widget'], 10, 1, 1);
        self::attachChoices($form, ['field_services_related', 'widget'], 10);
        // The menu parent element is built by menu_ui, possibly after this
        // hook runs, so it is handled after the form is built.
        $form['#after_build'][] = [self::class, 'menuParentChoicesAfterBuild'];
        $form['oit_advanced'] = [
          '#type' => 'inline_template',
          '#template' => '<details><summary>{{ summary }}</summary>
        <ul><li><a href="{{ icons_url }}" class="edit-button use-ajax" data-dialog-type="dialog" data-dialog-renderer="off_canvas" data-dialog-options="{&quot;width&quot;:400}">{{ icons_label }}</a></li><li><a href="{{ custom_js_url }}" target="_blank">{{ custom_js_label }}</a></li></ul>
        <h3>{{ flexbox_title }}</h3>
        <p>{{ flexbox_button | raw }}</p>
        <h3>{{ details_title }}</h3>
        <p>{{ details_button | raw }}</p>
        <p>{{ details_no_deets_button | raw }}</p>
        <h3>{{ columns_title }}</h3>
        <p>{{ columns_button | raw }}</p>
        <h3>{{ shortcode_block_title }}</h3>
        <p>{{ shortcode_block_button | raw }}</p>
        </details>',
          '#context' => [
            'summary' => $this->t('OIT advanced html'),
            'icons_url' => '/admin/config/content/shortcode_svg/svg_list',
            'icons_label' => $this->t('Icons shortcode panel'),
            'custom_js_url' => '/admin/config/development/asset-injector/js',
            'custom_js_label' => $this->t('Custom js/css (admin only)'),
            'flexbox_title' => $this->t('Flexbox Codez'),
            'flexbox_button' => '<button type="button" class="oit-copy" data-clipboard="flexBox">Copy flexbox</button>',
            'details_title' => $this->t('Details'),
            'details_button' => '<button type="button" class="oit-copy" data-clipboard="details">Copy details element</button>',
            'details_no_deets_button' => '<button type="button" class="oit-copy" data-clipboard="details-no-deets">Copy details element with class to hide show/hide links</button>',
            'columns_title' => $this->t('Columns'),
            'columns_button' => '<button type="button" class="oit-copy" data-clipboard="text-cols--3">Copy Columns class</button>',
            'shortcode_block_title' => $this->t('Shortcode Block embed'),
            'shortcode_block_button' => '<button type="button" class="oit-copy" data-clipboard="shortcode-block">Copy block shortcode embed</button>',
          ],
          '#weight' => 100,
        ];
        break;

      case "node_news_form":
      case "node_news_edit_form":
        $config = $this->configFactory->get('sympa.settings');
        $prod_email = $config->get('sympa_email_prod');

        if ($prod_email) {
          $form['#attached']['library'][] = 'oit/gin_sa';
        }

        // Group for page sub-type extra fields.
        $form['oit_news_extras'] = [
          '#title' => $this->t('News Extras'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 1,
          '#weight' => 100,
        ];
        $form['field_oit_category']['#group'] = 'oit_news_extras';
        $form['field_access_control_2']['#group'] = 'oit_news_extras';
        $form['taxonomy_vocabulary_11']['#group'] = 'oit_news_extras';
        $form['field_sympa_send']['#group'] = 'options';
        $form['field_oit_page_file_attatchment']['#group'] = 'oit_news_extras';
        $form['field_oit_news_front_image']['#group'] = 'oit_news_extras';
        $form['field_oit_page_related_content']['#group'] = 'oit_news_extras';
        self::attachChoicesTree($form, ['field_oit_category', 'widget'], 10, 1, 1);
        $form['#validate'][] = [self::class, 'newsCategoriesValidate'];
        // Add submit handler.
        $form['actions']['submit']['#submit'][] = [self::class, 'newsNodeFormSubmit'];
        break;

      case "user_login_form":
        // Remove any messages so they don't show up after login.
        $this->messenger->deleteAll();
        $config = $this->configFactory->get('oit.settings');
        $show_login_form = $config->get('show_login_form');
        $form['login_words'] = $this->loginWords();
        if (!$show_login_form) {
          // Cache is breaking the redirect, so kill it.
          $this->pageCacheKillSwitch->trigger();
          $dest_get = $this->requestStack->getCurrentRequest()->query->get('dest') ?? '';
          $destination_get = $this->requestStack->getCurrentRequest()->query->get('destination') ?? '';
          $destination = $this->buildLoginDestination($dest_get, $destination_get);
          // Drupal 10 add log message with $destination.
          $this->loggerFactory->get('oit')->notice('User login form redirecting to saml_login with destination: @destination', ['@destination' => $destination]);
          $this->sendRedirect('/saml/login' . $destination, 302);
          unset($form['name']);
          unset($form['pass']);
          unset($form['actions']);
          // The samlauth module renders its own login link on this branch, so
          // the extra SAML link is suppressed here.
          $form['login_words'] = $this->loginWords($this->t('Click below to login'), FALSE);
          $form['samlauth_auth_login_link']['#attributes']['class'][] = 'button';
          $form['samlauth_auth_login_link']['#attributes']['class'][] = 'ext';
          return;
        }
        break;

      // Imported from zap_initialize.
      case 'node_webform_form':
      case 'node_webform_edit_form':
        $form['oit_webform_extras'] = [
          '#title' => $this->t('Webform Extras'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 1,
          '#weight' => 100,
        ];
        $form['field_access_control_2']['#group'] = 'oit_webform_extras';
        $form['field_oit_category']['#group'] = 'oit_webform_extras';
        $form['#attached']['library'][] = 'webform/webform.element.choices';
        // Webform picker: options are grouped by webform category (optgroups).
        self::attachChoices($form, ['webform', 'widget', 0, 'target_id'], 10);
        self::attachChoicesTree($form, ['field_oit_category', 'widget'], 10, 1, 1);
        break;

      case 'node_tutorial_form':
      case 'node_tutorial_edit_form':
        $form['oit_page_extras'] = [
          '#title' => $this->t('Tutorial Extras'),
          '#type' => 'details',
          '#group' => 'advanced',
          '#open' => 1,
          '#weight' => 100,
        ];
        $form['field_access_control_2']['#group'] = 'oit_page_extras';
        $form['field_oit_category']['#group'] = 'oit_page_extras';
        $form['taxonomy_vocabulary_11']['#group'] = 'oit_page_extras';
        $form['field_tut_comp_type_d7']['#group'] = 'oit_page_extras';
        $form['upload']['#group'] = 'oit_page_extras';
        $form['#attached']['library'][] = 'webform/webform.element.choices';
        foreach (['field_tut_ref_service', 'field_tut_ref_tut', 'field_tut_back_btn'] as $field) {
          self::attachChoices($form, [$field, 'widget'], 10);
        }
        self::attachChoicesTree($form, ['field_oit_category', 'widget'], 10, 1, 1);
        break;
    }
  }

  /**
   * Turns a select element into a Choices.js element.
   *
   * Attaches the oit/choices library (webform's Choices behavior plus shared
   * CSS fixes) to the element, so callers need nothing else.
   *
   * @param array<string, mixed> $form
   *   The form array, passed by reference.
   * @param array<int, int|string> $parents
   *   The array parents of the select element within the form.
   * @param int $search_limit
   *   The Choices searchResultLimit option; -1 means unlimited.
   * @param string $class
   *   The class that selects the JS behavior initializing Choices. Defaults
   *   to webform's generic Choices behavior.
   * @param array<string, string> $attributes
   *   Extra HTML attributes to set on the element.
   * @param list<string> $libraries
   *   Extra libraries to attach after oit/choices.
   */
  public static function attachChoices(array &$form, array $parents, int $search_limit, string $class = 'js-webform-choices', array $attributes = [], array $libraries = []): void {
    // Walk down by reference instead of using NestedArray::getValue(), whose
    // untyped by-ref parameter would erase the form array's key type.
    $element = &$form;
    foreach ($parents as $parent) {
      if (!is_array($element) || !array_key_exists($parent, $element)) {
        return;
      }
      $element = &$element[$parent];
    }
    $element['#attributes']['class'][] = $class;
    $element['#attributes']['data-options'] = json_encode(['searchResultLimit' => $search_limit]);
    foreach ($attributes as $name => $value) {
      $element['#attributes'][$name] = $value;
    }
    // Choices plus shared fixes (dropdown z-index above CKEditor toolbars).
    $element['#attached']['library'][] = 'oit/choices';
    foreach ($libraries as $library) {
      $element['#attached']['library'][] = $library;
    }
  }

  /**
   * Turns a hierarchical select into a Choices.js element with level styling.
   *
   * Uses its own class instead of js-webform-choices: js/oit_choices_tree.js
   * initializes it so it can turn the dash depth prefixes into per-level
   * classes before Choices reads the options. Attaches the oit/choices_tree
   * library to the element, so callers need nothing else.
   *
   * @param array<string, mixed> $form
   *   The form array, passed by reference.
   * @param array<int, int|string> $parents
   *   The array parents of the select element within the form.
   * @param int $search_limit
   *   The Choices searchResultLimit option; -1 means unlimited.
   * @param int $step
   *   Dashes per level in the option labels: 2 for menus ("-- "), 1 for
   *   taxonomy ("-").
   * @param int $offset
   *   Added to each option's depth so top-level items get depth 1. Use 0 for
   *   menus (the "<Menu>" roots are depth 0) and 1 for taxonomy.
   */
  public static function attachChoicesTree(array &$form, array $parents, int $search_limit, int $step, int $offset): void {
    self::attachChoices($form, $parents, $search_limit, 'oit-choices-tree', [
      'data-tree-step' => (string) $step,
      'data-tree-offset' => (string) $offset,
    ], ['oit/choices_tree']);
  }

  /**
   * Form #after_build callback applying Choices to the menu parent select.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public static function menuParentChoicesAfterBuild(array $form, FormStateInterface $form_state): array {
    self::attachChoicesTree($form, ['menu', 'link', 'menu_parent'], -1, 2, 0);
    return $form;
  }

  /**
   * Sends a redirect response.
   *
   * A single seam for the two form_alter() call sites that redirect from
   * inside the hook. See the @todo (C1) notes at each call site: calling
   * send() here bypasses the Symfony kernel response pipeline, but replacing
   * that with a #submit handler or KernelEvents::RESPONSE subscriber is
   * deferred. This method only emits the redirect; it does not return or
   * otherwise affect control flow, since the two call sites diverge
   * afterwards.
   *
   * @param string $url
   *   The URL to redirect to.
   * @param int $status
   *   The HTTP status code for the redirect.
   */
  protected function sendRedirect(string $url, int $status = 302): void {
    $response = new RedirectResponse($url, $status);
    $response->send();
  }

  /**
   * Builds the login page intro render array.
   *
   * The multipass SVG is rendered server side so it is present on first paint.
   * It cannot go through '#markup', which strips SVG elements through
   * Xss::filterAdmin().
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $text
   *   Optional text to show below the SVG.
   * @param bool $saml_link
   *   Whether to render a SAML login link below the SVG. Pass FALSE where
   *   samlauth already supplies its own login link.
   *
   * @return array<string, mixed>
   *   A render array for the 'login_words' form element.
   */
  protected function loginWords(?TranslatableMarkup $text = NULL, bool $saml_link = TRUE): array {
    $svg = '';
    $file = $this->extensionPathResolver->getPath('module', 'oit') . '/images/multipass.svg';
    if (is_readable($file)) {
      $svg = Markup::create(file_get_contents($file));
    }

    return [
      '#type' => 'inline_template',
      '#template' => '<div class="login_text">{{ svg }}{% if text %}<p>{{ text }}</p>{% endif %}{% if saml_url %}<p class="saml-login"><a href="{{ saml_url }}" class="button ext">{{ saml_label }}</a></p>{% endif %}</div>',
      '#context' => [
        'svg' => $svg,
        'text' => $text,
        'saml_url' => $saml_link ? $this->samlLoginUrl() : '',
        'saml_label' => $this->t('Saml Login'),
      ],
      '#attached' => [
        'library' => ['oit/login_multipass'],
      ],
      // The destination varies with the query string that brought the user
      // here, so the rendered link must vary with it too.
      '#cache' => [
        'contexts' => ['url.query_args'],
      ],
      '#weight' => -10,
    ];
  }

  /**
   * Builds the SAML login URL carrying the page that sent the user to login.
   *
   * Core appends a 'destination' query parameter when it bounces an anonymous
   * user to the login form, and some older links use 'dest'. Both are honoured
   * here, the same way the account menu login link does it.
   *
   * @return string
   *   The SAML login path, with a 'destination' query when one is available.
   *
   * @see \Drupal\oit\Hook\MenuHooks::preprocessMenu()
   */
  protected function samlLoginUrl(): string {
    $request = $this->requestStack->getCurrentRequest();
    $dest = (string) ($request?->query->get('dest') ?? '');
    $destination = (string) ($request?->query->get('destination') ?? '');

    return '/saml/login' . $this->buildLoginDestination($dest, $destination);
  }

  /**
   * Builds the default values for the captcha point add form.
   *
   * @param mixed $webform_id
   *   The raw 'webform_id' value from the query string.
   *
   * @return array<string, string>|null
   *   An array with 'label' and 'formId' default values, or NULL when the
   *   webform id is missing or not a positive integer.
   */
  protected function captchaPointDefaults(mixed $webform_id): ?array {
    $webform_id = is_numeric($webform_id) ? intval($webform_id) : 0;

    if ($webform_id === 0) {
      return NULL;
    }

    return [
      'label' => 'webform_' . $webform_id,
      'formId' => 'webform_add_' . $webform_id,
    ];
  }

  /**
   * Determines whether a search key triggers the space monkey easter egg.
   *
   * @param mixed $keys
   *   The raw 'keys' value from the search query string.
   *
   * @return bool
   *   TRUE when the sanitized, lower-cased key matches a space monkey spelling.
   */
  protected function isSpaceMonkey(mixed $keys): bool {
    $search_key = isset($keys) ? Xss::filter(strtolower((string) $keys)) : '';

    return in_array($search_key, ['space monkey', 'space+monkey', 'spacemonkey'], TRUE);
  }

  /**
   * Builds the login redirect destination query fragment.
   *
   * The 'destination' value takes precedence over 'dest' when both are present
   * and internal. External URLs are rejected to prevent open redirects.
   *
   * @param string $dest
   *   The raw 'dest' query value.
   * @param string $destination
   *   The raw 'destination' query value.
   *
   * @return string
   *   A '?destination=...' fragment, or an empty string when neither value is
   *   a usable internal path.
   */
  protected function buildLoginDestination(string $dest, string $destination): string {
    $result = '';

    if (!empty($dest) && !UrlHelper::isExternal($dest)) {
      $result = '?destination=' . urlencode(Xss::filter($dest));
    }
    if (!empty($destination) && !UrlHelper::isExternal($destination)) {
      $result = '?destination=' . urlencode(Xss::filter($destination));
    }

    return $result;
  }

  /**
   * Shows a warning on webform nodes and entities during the security window.
   *
   * Displayed Wednesday 1600–2200 UTC to administrator and pseudo_admin roles.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param string $form_id
   *   The form ID.
   * @param \DateTimeInterface|null $now
   *   The reference time to evaluate the window against. Defaults to the
   *   current UTC time. Primarily injectable to make the window testable.
   */
  protected function securityWindowWarning(array &$form, string $form_id, ?\DateTimeInterface $now = NULL): void {
    // Only act on webform submission forms (nodes) or webform entity forms.
    $is_webform_node = array_key_exists('#webform_id', $form);
    $is_webform_entity = str_starts_with($form_id, 'webform_') && str_ends_with($form_id, '_form');
    if (!$is_webform_node && !$is_webform_entity) {
      return;
    }

    // Only show to administrator and pseudo_admin roles.
    $roles = $this->currentUser->getRoles();
    if (!in_array('administrator', $roles) && !in_array('pseudo_admin', $roles)) {
      return;
    }

    // Check if it's Wednesday between 1600 and 2200 UTC.
    $now = $now ?? new \DateTime('now', new \DateTimeZone('UTC'));
    // ISO: 3 = Wednesday.
    $day_of_week = (int) $now->format('N');
    // 0–23.
    $hour = (int) $now->format('G');
    if ($day_of_week !== 3 || $hour < 16 || $hour >= 22) {
      return;
    }

    $emoji = '🚨🚨🚨🚨';
    $message = $this->t("@emoji This is the deployment window. The sites config will be backed up around 11am and any changes will be subject to loss if there's a deployment today. @emoji", ['@emoji' => $emoji]);

    $this->messenger->addMessage($message, 'warning');
  }

  /**
   * Submit handler for the news node form.
   *
   * Un-promotes other news nodes when a news node is promoted.
   *
   * Static so the callback stored in the cached form array does not
   * serialize this hook class and its injected services.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function newsNodeFormSubmit(array &$form, FormStateInterface $form_state): void {
    if (!$form_state->getValue(['promote', 'value'])) {
      return;
    }

    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface) {
      return;
    }
    $node_id = $form_object->getEntity()->id();
    $node_storage = \Drupal::entityTypeManager()->getStorage('node');

    $nids = $node_storage->getQuery()
      ->condition('type', 'news')
      ->condition('promote', 1)
      ->condition('nid', $node_id, '!=')
      ->accessCheck(TRUE)
      ->sort('created', 'DESC')
      ->execute();

    foreach ($node_storage->loadMultiple($nids) as $node) {
      $node->set('promote', 0);
      $node->set('field_sympa_send', 0);
      $node->save();
    }
  }

  /**
   * Shared: Set domain defaults on form for the given domain.
   *
   * Used by oit and oda modules to auto-fill domain access/source fields.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param string $domain_name
   *   The domain name (e.g. 'oit', 'oda').
   * @param string $domain_id
   *   The domain ID (e.g. 'oit_colorado_edu', 'oda_colorado_edu').
   */
  public static function setDomainDefaults(array &$form, $domain_name, $domain_id): void {
    if (isset($form['field_domain_access'])) {
      $env = getenv('PANTHEON_ENVIRONMENT');

      // Add on dev, test, and live.
      if ($env != 'local' && strpos($env, 'md-') !== 0) {

        // Auto fill for admins as they are the only ones that can see the field
        // to set it.
        if (in_array('administrator', \Drupal::currentUser()->getRoles())) {
          $form['field_domain_access']['widget']['#default_value'][] = $domain_id;
          $form['field_domain_source']['widget']['#default_value'][] = $domain_id;
        }

        // Force access and source if not set.
        $form['#oit_domain'] = ['name' => $domain_name, 'id' => $domain_id];
        array_unshift($form['actions']['submit']['#submit'], [self::class, 'setDomainSubmit']);
      }
      else {
        // Disable source locally.
        $form['field_domain_source']['widget']['#default_value'] = [];
        $form['field_domain_source']['widget']['#default_value'][] = '_none';
      }
    }
  }

  /**
   * Submit handler to force domain access/source values.
   *
   * Reads the domain set on the form by self::setDomainDefaults(). Static so
   * the callback stored in the cached form array does not serialize this hook
   * class and its injected services.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function setDomainSubmit(array &$form, FormStateInterface $form_state): void {
    if (!isset($form['#oit_domain'])) {
      return;
    }

    ['name' => $domain_name, 'id' => $domain_id] = $form['#oit_domain'];
    $domain = \Drupal::service('oit.domain')->getDomain();
    if ($domain == $domain_name && (!$form_state->getValues()['field_domain_access'] || !$form_state->getValues()['field_domain_source'])) {
      $form_state->setValue('field_domain_access', ['target_id' => $domain_id]);
      $form_state->setValue('field_domain_source', ['target_id' => $domain_id]);
    }
  }

  /**
   * Submit handler for the service dashboard category term form.
   *
   * Queues the term name in the oit_dashboard_add state for later GitHub
   * action processing. Static so the callback stored in the cached form array
   * does not serialize this hook class and its injected services.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function dashboardCategoryAddSubmit(array &$form, FormStateInterface $form_state): void {
    $name = Xss::filter($form_state->getValue('name')[0]['value']);
    $dashboard_state = \Drupal::state()->get('oit_dashboard_add');

    if ($dashboard_state) {
      $dashboard_state = json_decode($dashboard_state, TRUE);
    }

    $dashboard_state[] = $name;

    // Add term_name to a drupal state for future GH action processing.
    \Drupal::state()->set('oit_dashboard_add', json_encode($dashboard_state));
  }

  /**
   * Submit handler for the service dashboard category term delete form.
   *
   * Queues the term name in the oit_dashboard_delete state for later GitHub
   * action processing. Static so the callback stored in the cached form array
   * does not serialize this hook class and its injected services.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function dashboardCategoryDeleteSubmit(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface) {
      return;
    }
    $term = $form_object->getEntity();
    if (!$term instanceof TermInterface) {
      return;
    }
    $term_name = $term->getName();

    $dashboard_state = \Drupal::state()->get('oit_dashboard_delete');

    if ($dashboard_state) {
      $dashboard_state = json_decode($dashboard_state, TRUE);
    }

    $dashboard_state[] = $term_name;

    // Add term_name to a drupal state for future GH action processing.
    \Drupal::state()->set('oit_dashboard_delete', json_encode($dashboard_state));
  }

  /**
   * Validate handler that blocks emptying the body of an existing node.
   *
   * Static so the callback stored in the cached form array does not serialize
   * this hook class and its injected services.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function gpBodyValidate(array &$form, FormStateInterface $form_state): void {
    $body = $form_state->getValue('body');
    $body_value = $body[0]['value'];

    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface) {
      return;
    }
    $node = $form_object->getEntity();
    if (!$node instanceof NodeInterface) {
      return;
    }
    if ($node->isNew()) {
      return;
    }

    $old_body = (string) $node->get('body')->value;

    if (trim($body_value) == '' && !empty(trim($old_body))) {
      $form_state->setErrorByName('body', new TranslatableMarkup('You went from having body content to none. As a hall monitor, I will not allow such tomfoolery.'));
    }
  }

  /**
   * Validate handler requiring news to have a Service and a News category.
   *
   * Term 885 is the Service parent and 889 the News parent. Static so the
   * callback stored in the cached form array does not serialize this hook
   * class and its injected services.
   *
   * @param array<string, mixed> $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function newsCategoriesValidate(array &$form, FormStateInterface $form_state): void {
    $categories = $form_state->getValue('field_oit_category');
    $parent_cat = [];
    if (isset($categories)) {
      foreach ($categories as $category) {
        $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load($category['target_id']);
        $parent_term_id = $term->parent->target_id;
        $parent_cat[] = $parent_term_id;
      }
    }
    $cat_type = '';
    if (!in_array('885', $parent_cat)) {
      $cat_type = 'Service';
    }
    if (!in_array('889', $parent_cat)) {
      if ($cat_type == 'Service') {
        $cat_type .= ' & ';
      }
      $cat_type .= 'News';
    }
    if (!empty($cat_type)) {
      $form_state->setErrorByName('field_oit_category', new TranslatableMarkup('Please select a @type category', ['@type' => $cat_type]));
    }
  }

}
