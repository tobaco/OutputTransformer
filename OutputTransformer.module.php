<?php namespace ProcessWire;

/**
 * OutputTransformer
 *
 * Post-processes the HTML of rendered pages in three Page::render after-hooks:
 * cleanup (minify), typografy (typographer per language), replace (mb_ereg rules).
 *
 * @author AT / atis.pro
 * @author Claude
 *
 * 13.08.26, 11.09.26, 18.10.26
 */

class OutputTransformer extends WireData implements Module, ConfigurableModule {

	public static function getModuleInfo() {
		return array(
			'title' => 'OutputTransformer',
			'version' => '0.7.0',
			'summary' => 'Strips extra symbols from output, performs typographics, replacements etc.',
			'author' => 'AT / atis.pro',
			'href' => 'http://atis.pro',
			'singular' => true,
			'autoload' => true,
			'icon' => 'file-o',
		);
	}

	const LOG = 'outputtransformer';

	//elements typografy and replace have no business in: code, css, form values
	const OFF_LIMITS = array('script', 'style', 'textarea');

	//loaded in init(), not at the top of the file: a deploy that uploads this file
	//before its helpers must leave pages untransformed for a moment, not fatal
	//(static:: so tests/smoke.php can name a missing one)
	const HELPERS = array('OutputTransformerMasker.php', 'OutputTransformerCleanup.php');

	const STAGES = array('cleanup', 'typografy', 'replace');

	//typograf method => the class it needs
	const TYPOGRAFS = array(
		'typografIntl' => 'PHP_Typography\\PHP_Typography',
		'typografCyr' => 'EMT\\EMTypograph',
	);

	//Intl, scope "punctuation": the php-typography rules switched off, so only quotes, dashes
	//and ellipses change (no hyphens, no <span> wrappers, no added spaces or nbsp)
	const INTL_MARKUP_RULES = array(
		'set_hyphenation', 'set_smart_diacritics', 'set_smart_marks', 'set_smart_math', 'set_smart_exponents',
		'set_smart_fractions', 'set_smart_ordinal_suffix', 'set_smart_area_units', 'set_single_character_word_spacing',
		'set_fraction_spacing', 'set_unit_spacing', 'set_numbered_abbreviation_spacing', 'set_dash_spacing',
		'set_space_collapse', 'set_dewidow', 'set_wrap_hard_hyphens', 'set_wrap_urls', 'set_wrap_emails',
		'set_style_ampersands', 'set_style_caps', 'set_style_initial_quotes', 'set_style_numbers',
		'set_style_hanging_punctuation',
	);

	//Intl quote styles: setting value => php-typography primary and secondary style
	const INTL_QUOTES = array(
		'de' => array('doubleLow9Reversed', 'singleLow9Reversed'),
		'deGuillemets' => array('doubleGuillemetsReversed', 'singleGuillemetsReversed'),
		'ch' => array('doubleGuillemets', 'singleGuillemets'),
	);

	//Intl dash styles a setting may name (php-typography Dash_Style values)
	const INTL_DASHES = array('traditionalUS', 'international', 'internationalNoHairSpaces');

	//typograf method => its Composer package
	const PACKAGES = array(
		'typografIntl' => 'mundschenk-at/php-typography',
		'typografCyr' => 'atispro/emt-php8',
	);

	//never transformed, whatever the "No ... page templates" settings say
	const SKIP_TEMPLATES = array('admin');

	/**
	 * Stages whose <no-x> markers hookStripMarkers() removes: the ones that do not run
	 *
	 * @var array
	 *
	 */
	protected $strippedStages = array();

	public function init() {
		foreach(static::HELPERS as $helper) {
			if(!is_file(__DIR__ . "/$helper")) {
				$this->logLine("$helper is missing -- no transformations until it is there");
				$this->addStripHook(self::STAGES);
				return;
			}
			require_once(__DIR__ . "/$helper");
		}

		$this->addHookAfter('Modules::saveConfig', $this, 'hookAfterSaveConfig');

		if(!$this->isEnabled || $this->isEnabled == '') {
			$this->addStripHook(self::STAGES);
			return;
		}

		$off = array();
		foreach(self::STAGES as $stage) {
			$priority = $this->get("{$stage}Priority");
			if($priority === '') {
				$off[] = $stage;
				continue;
			}
			$this->addHookAfter('Page::render', $this, 'hook' . ucfirst($stage), array('priority' => $priority ?: -1));
		}
		$this->addStripHook($off);
	}

	/**
	 * A stage that does not run still owes the page the removal of its <no-x> markers: an
	 * unknown element like <no-cleanup> inside <head> closes the head, and everything after
	 * it is reparented into the body.
	 *
	 */
	protected function addStripHook(array $stages) {
		if(!count($stages)) return;
		$this->strippedStages = $stages;
		$this->addHookAfter('Page::render', $this, 'hookStripMarkers', array('priority' => -1));
	}

	/**
	 * Removes the <no-x> marker tags of the given stages, nothing else
	 *
	 * Needs no helper class, so it also works when the helpers are missing.
	 *
	 * @param string $html
	 * @param array $stages
	 * @return string
	 *
	 */
	public static function stripMarkers($html, array $stages) {
		if(!is_string($html) || $html === '' || !count($stages) || stripos($html, 'no-') === false) return $html;
		$names = implode('|', array_map(function($stage) { return preg_quote($stage, '~'); }, $stages));
		$out = preg_replace('~</?no-(?:' . $names . ')\b[^>]*>~i', '', $html);
		return is_string($out) ? $out : $html;
	}

	public function hookStripMarkers(HookEvent $event) {
		if(!$this->appliesTo($event)) return;
		$event->return = self::stripMarkers($event->return, $this->strippedStages);
	}

	/**
	 * Whether a Page::render call is one this module may touch at all
	 *
	 * Only the page being viewed, rendered as a whole, as HTML, and never the admin. Partial
	 * renders are left alone, markers included: they end up inside the page that is viewed,
	 * which is transformed once, as a whole.
	 *
	 */
	protected function appliesTo(HookEvent $event) {
		$page = $event->object;
		if(!$page instanceof Page || !$page->template) return false;
		if(in_array($page->template->name, self::SKIP_TEMPLATES, true)) return false;
		if(!$this->isPageView($page, $event->arguments())) return false;
		return $this->isHtmlResponse($page);
	}

	/**
	 * Whether this render is the page being viewed, not a partial render
	 *
	 * Partial: another page's render() (as StaticPages::cachePage() checks), or the viewed page
	 * rendering a field or another file of itself ($page->render('body'), render('file.php')).
	 *
	 * @param Page $page
	 * @param array $arguments Arguments of the render() call
	 * @return bool
	 *
	 */
	public function isPageView(Page $page, array $arguments = array()) {
		if($page !== $this->wire()->page) return false;
		$first = $arguments[0] ?? null;
		if(is_string($first) && $first !== '') return false;
		if(is_array($first) && !empty($first['filename'])) return false;
		return true;
	}

	/**
	 * Whether the response is HTML: by the template's content type, then by a Content-Type
	 * header the template may have sent itself
	 *
	 * @param Page $page
	 * @param array|null $headers Headers to check, headers_list() when omitted
	 * @return bool
	 *
	 */
	public function isHtmlResponse(Page $page, ?array $headers = null) {
		$type = (string) $page->template->contentType;
		if($type !== '') {
			if(strpos($type, '/') === false) {
				$types = $this->wire()->config->contentTypes;
				$type = is_array($types) && isset($types[$type]) ? $types[$type] : $type;
			}
			if(!self::isHtmlType($type)) return false;
		}
		if($headers === null) $headers = headers_list();
		foreach(array_reverse($headers) as $header) {
			if(stripos($header, 'content-type:') !== 0) continue;
			return self::isHtmlType(substr($header, 13));
		}
		return true;
	}

	protected static function isHtmlType($type) {
		list($mime) = explode(';', strtolower($type), 2);
		return in_array(trim($mime), array('', 'html', 'text/html', 'application/xhtml+xml'), true);
	}

	/**
	 * On this module's settings screen: warn about typografs that are set but not installed
	 *
	 */
	public function ready() {
		$page = $this->wire()->page;
		if(!$page || !$page->template || $page->template->name !== 'admin') return;
		if((string) $page->process !== 'ProcessModule') return;
		if($this->wire()->input->get('name') !== $this->className()) return;
		foreach($this->missingTypografs() as $key => $class) {
			$this->warning("OutputTransformer, $key: $class is not installed, so this typograf does nothing. Install it with Composer.");
		}
	}

	public function hookAfterSaveConfig(HookEvent $event) {
		//settings of this module only: report keep patterns that do not compile
		$module = $event->arguments(0);
		$class = is_object($module) ? $module->className() : wireClassName((string) $module);
		if($class !== $this->className()) return;

		$data = $this->wire()->modules->getConfig($this);
		foreach(self::STAGES as $transformation) {
			$field = 'keep' . ucfirst($transformation) . 'Patterns';
			OutputTransformerMasker::userRules($data[$field] ?? '', function($message) use ($transformation) {
				$this->warning("OutputTransformer, $transformation: $message -- it will be skipped");
			});
		}

		//replace rules that do not compile, and patterns left without a replacement line
		$bys = self::lines($data['replaceBys'] ?? '');
		foreach(self::lines($data['replaceWhats'] ?? '') as $i => $what) {
			if($what === '') continue;
			$line = $i + 1;
			if(!is_string(@mb_ereg_replace($what, '', ''))) {
				$this->warning("OutputTransformer, replace: line $line, $what, is not a valid mb_ereg pattern -- it will be skipped");
			} else if(!array_key_exists($i, $bys)) {
				$this->warning("OutputTransformer, replace: line $line, $what, has no replacement line -- it will be skipped");
			}
		}
	}

	/**
	 * Lines of a settings textarea, whatever the line breaks
	 *
	 * Core turns CRLF into LF on save, but values stored before that, or by other means, may
	 * still carry \r: split on any line break, so no pattern ends in an invisible \r.
	 *
	 * @param string|null $text
	 * @return array
	 *
	 */
	public static function lines($text) {
		return preg_split('~\R~', (string) $text);
	}

	/**
	 * Typographs an HTML fragment that is not part of a rendered page, e.g. markup a template
	 * sends inside a JSON response, with the same settings, masking and <no-typografy> wrappers
	 * as a page. Does nothing (only removes the markers) when the module is disabled or the
	 * typografy stage is off.
	 *
	 * @param string $html
	 * @return string
	 *
	 */
	public function typografyFragment($html) {
		$html = (string) $html;
		if($html === '') return $html;
		if(!$this->isEnabled || $this->get('typografyPriority') === '' || !$this->helpersPresent()) {
			return self::stripMarkers($html, array('typografy'));
		}
		return $this->apply($html, 'typografy');
	}

	/**
	 * Typographs plain text (no markup), e.g. a title in a JSON value: the text is escaped,
	 * typographed as a fragment and returned as plain text again
	 *
	 * @param string $text
	 * @return string
	 *
	 */
	public function typografyText($text) {
		$text = (string) $text;
		if(trim($text) === '') return $text;
		$html = $this->typografyFragment(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
		return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function helpersPresent() {
		foreach(static::HELPERS as $helper) {
			if(!is_file(__DIR__ . "/$helper")) return false;
		}
		return true;
	}

	public function hookTypografy(HookEvent $event) {
		if(!$this->appliesTo($event)) return;
		$event->return = $this->transform($event->object, $event->return, 'typografy');
	}

	public function hookReplace(HookEvent $event) {
		if(!$this->appliesTo($event)) return;
		$event->return = $this->transform($event->object, $event->return, 'replace');
	}

	public function hookCleanup(HookEvent $event) {
		if(!$this->appliesTo($event)) return;
		$event->return = $this->transform($event->object, $event->return, 'cleanup');
	}

	private function transform($page, $html, $transformation) {
		//no-transform template pages still lose this stage's <no-x> wrapper tags
		if(!$this->canTransformBy($page, $transformation)) return self::stripMarkers($html, array($transformation));
		return $this->apply($html, $transformation);
	}

	private function canTransformBy($page, $transformation) {
		//the page's template must not be in "No <stage> page templates". Stored as an array of
		//IDs; anything else (a single ID, a string) is read as a list instead of a TypeError
		$denied = $this->get('no' . ucfirst($transformation) . 'Templates');
		if(empty($denied)) return true;
		if(!is_array($denied)) $denied = preg_split('~[\s,|]+~', (string) $denied, -1, PREG_SPLIT_NO_EMPTY);
		return !in_array((int) $page->template->id, array_map('intval', $denied), true);
	}

	private function apply($html, $transformationName) {
		//masks what the transformation must not touch, runs it, puts the masked parts back;
		//on any failure the page goes out untransformed rather than broken or blank

		$log = function($message) { $this->logLine($message); };

		//<no-x> wrappers first: their content is kept, the wrapper tags dropped
		$rules = array(OutputTransformerMasker::wrapperRule($transformationName));

		//cleanup knows script, pre, textarea and style itself; the other two do not
		if($transformationName !== 'cleanup') $rules[] = OutputTransformerMasker::elementRule(self::OFF_LIMITS);

		//"Keep these untouched" from the settings
		$keepPatterns = $this->{'keep' . ucfirst($transformationName) . 'Patterns'};
		$rules = array_merge($rules, OutputTransformerMasker::userRules($keepPatterns, $log));

		return OutputTransformerMasker::run($html, $transformationName, function($masked) use ($transformationName) {
			return $this->$transformationName($masked);
		}, $rules, $log);
	}

	/**
	 * Saves a line to the module log, once per message per request: a broken pattern must not
	 * write a line per render. Not named log(): that would shadow the hookable Wire::log().
	 *
	 */
	private function logLine($message) {
		static $logged = array();
		if(isset($logged[$message])) return;
		$logged[$message] = true;
		$this->wire()->log->save(self::LOG, $message);
	}

	private function cleanup($html) {
		//see OutputTransformerCleanup.php; null on a PCRE error, which apply() treats as failure
		return OutputTransformerCleanup::run($html);
	}

	/**
	 * Name of the current user's language, 'default' on a site without LanguageSupport
	 *
	 * Its typograf setting is typograf_<name>; the default language is named 'default' too,
	 * so a site that gets LanguageSupport later keeps its setting.
	 *
	 */
	public function languageName() {
		$user = $this->wire()->user;
		$language = $user ? $user->get('language') : null;
		return $language instanceof Page && $language->id ? (string) $language->name : 'default';
	}

	private function typografy($html) {
		//none: empty, or "0", which the select's empty first option (key 0) saves
		$method = (string) $this->get('typograf_' . $this->languageName());
		if(!$method) return $html;

		//only the typograf methods: a value naming anything else falls back to Intl, as it did
		if(!isset(self::TYPOGRAFS[$method])) $method = 'typografIntl';
		return $this->$method($html);
	}

	/**
	 * The typograf classes the settings ask for and Composer did not install
	 *
	 * @return array typograf_<language> setting => class
	 *
	 */
	public function missingTypografs() {
		$missing = array();
		foreach($this->wire()->modules->getConfig($this) as $key => $method) {
			if(strpos($key, 'typograf_') !== 0 || !$method || !is_string($method)) continue;
			$class = self::TYPOGRAFS[$method] ?? self::TYPOGRAFS['typografIntl'];
			if(!class_exists($class)) $missing[$key] = $class;
		}
		return $missing;
	}

	/**
	 * Logs a missing typograf class once a day: every render would otherwise add a line
	 *
	 */
	protected function typografMissing($method) {
		$class = self::TYPOGRAFS[$method];
		$cache = $this->wire()->cache;
		$key = "missing-$method";
		if($cache) {
			if($cache->getFor($this, $key)) return;
			$cache->saveFor($this, $key, 1, WireCache::expireDaily);
		}
		$this->logLine("typografy: $class is not installed, so the $method typograf does nothing (composer require " . self::PACKAGES[$method] . ')');
	}

	private function typografIntl($html) {
		//uses mundschenk-at typograf
		if(!class_exists(self::TYPOGRAFS['typografIntl'])) {
			$this->typografMissing('typografIntl');
			return $html;
		}

		//language name => php-typography hyphenation language (its src/lang/<code>.json)
		$locales = array(
			'en' => 'en-US',
			'fr' => 'fr',
			'es' => 'es',
			'de' => 'de',
			'ru' => 'ru',
		);

		$locale = $locales[$this->languageName()] ?? 'en-US';

		$settings = new \PHP_Typography\Settings();
		if($this->intlScope === 'punctuation') {
			//only quotes, dashes and ellipses: every rule that adds markup, spaces or hyphens is off
			foreach(self::INTL_MARKUP_RULES as $rule) $settings->$rule(false);
			$settings->set_smart_quotes(true);
			$settings->set_smart_dashes(true);
			$settings->set_smart_ellipses(true);
		} else {
			$settings->set_hyphenation(true);
			$settings->set_hyphenation_language($locale);
		}
		if(isset(self::INTL_QUOTES[$this->intlQuotes])) {
			[$primary, $secondary] = self::INTL_QUOTES[$this->intlQuotes];
			$settings->set_smart_quotes_primary($primary);
			$settings->set_smart_quotes_secondary($secondary);
		}
		if(in_array($this->intlDashes, self::INTL_DASHES, true)) $settings->set_smart_dashes_style($this->intlDashes);

		//php-typography returns a whole document (with a doctype) unchanged, as its parser rejects
		//it; up to 0.5.1 full pages were therefore never typographed. The body is processed as a
		//fragment, head and doctype stay as they are
		$typo = new \PHP_Typography\PHP_Typography();
		if(preg_match('~^(.*?<body\b[^>]*>)(.*)(</body>.*)$~is', $html, $m)) {
			return $m[1] . $typo->process($m[2], $settings) . $m[3];
		}
		return $typo->process($html, $settings);
	}

	private function typografCyr($html) {
		//uses EMT-php8 typograf from https://mdash.ru/, https://atis.pro/ version
		if(!class_exists(self::TYPOGRAFS['typografCyr'])) {
			$this->typografMissing('typografCyr');
			return $html;
		}

		$options = array(
			'Etc.split_number_to_triads' => 'off',
			'OptAlign.all' => 'off',
			'Space.bracket_fix' => 'off',
			'Text.breakline' => 'off',
			'Text.email' => 'off',
			'Text.paragraphs' => 'off',
			//settings, off unless checked, as in OutputFilter: links made of plain-text URLs,
			//spaces added after punctuation
			'Text.auto_links' => $this->emtAutoLinks ? 'on' : 'off',
			'Space.autospace_after' => $this->emtAutospaceAfter ? 'on' : 'off',
		);

		$html = \EMT\EMTypograph::fast_apply($html, $options);

		return $html;
	}

	/**
	 * Line N of "Replace what" is replaced by line N of "Replace by"
	 *
	 * A blank pattern line, or one with no replacement line, is skipped. An empty replacement
	 * line skips its rule too, as it always did, unless "Empty replacement deletes" is on. "0"
	 * is a replacement like any other. A rule that fails is skipped and logged; the others run.
	 *
	 */
	private function replace($html) {
		if(!$this->replaceWhats || $this->replaceWhats == '') return $html;

		$replaceBys = self::lines($this->replaceBys);
		$emptyDeletes = (bool) $this->replaceEmptyDeletes;

		foreach(self::lines($this->replaceWhats) as $i => $replaceWhat) {
			if($replaceWhat === '' || !array_key_exists($i, $replaceBys)) continue;
			$replaceBy = $replaceBys[$i];
			if($replaceBy === '' && !$emptyDeletes) continue;

			//one pass over the whole page per rule: fine for tens of rules
			$out = @mb_ereg_replace($replaceWhat, $replaceBy, $html);
			if(!is_string($out)) {
				$this->logLine('replace: rule ' . ($i + 1) . " skipped, $replaceWhat failed");
				continue;
			}
			$html = $out;
		}
		return $html;
	}

}
