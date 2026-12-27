<?php


class View {
	public static $compileTemplates = [];
	public static $routesPaths = [];
	public static $pathsCache = [];

	const LAYOUT_TEMPLATE = '~#LAYOUT[ \t]+([a-zA-Z0-9_./\\\\-]+\.html)~';
	const LAYOUT_TEMPLATE_WITH_NEWLINE = '~#LAYOUT[ \t]+[a-zA-Z0-9_./\\\\-]+\.html\r?\n?~';

	public static $template_patterns = [];
	public static $template_replacements = [];
	public static $compileTemplatesReverted = [];
	public static $compiledTemplatesRegistry = [];
	public static $currentTemplatesRoot = "";
	public static $registeredTempates = [];
	private static array $directives = [];

	/** Register a block compiler receiving its argument and literal body. */
	public static function directive(string $name, callable $compiler): void
	{
		if (!preg_match('~^[a-zA-Z_][a-zA-Z0-9_-]*$~D', $name) || $name === 'foreach') {
			throw new InvalidArgumentException("Invalid directive name: $name");
		}
		static::$directives[$name] = $compiler;
		static::$compiledTemplatesRegistry = [];
	}

	public static function setTemplateRoot($currentTemplatesRoot){
		static::$currentTemplatesRoot = rtrim(str_replace('\\', '/', $currentTemplatesRoot), '/');
	}

	public static function addTemplate($templateFullPath){
		$path = str_replace('\\', '/', $templateFullPath);
		if (!isset(static::$registeredTempates[$path])) {
			static::$registeredTempates[$path] = true;
			static::$compileTemplates[] = $path;
		}
	}

	public static function addTemplates($templates){
		foreach ($templates as $template) {
			static::addTemplate($template);
		}
	}

	public static function hasTemplate(string $path): bool
	{
		$path = str_replace('\\', '/', $path);
		return isset(static::$registeredTempates[$path])
			|| (str_starts_with($path, '/') && isset(static::$registeredTempates[static::$currentTemplatesRoot . $path]));
	}

	public static function getAbsolutePath($path) {
		$path = str_replace('\\', '/', $path);
		$parts = [];
		foreach (explode('/', $path) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			if ($part === '..') {
				array_pop($parts);
			} else {
				$parts[] = $part;
			}
		}

		$prefix = str_starts_with($path, '/') ? DIRECTORY_SEPARATOR : '';
		return $prefix . implode(DIRECTORY_SEPARATOR, $parts);
	}

	public static function getTemplateByFile($file, ?string $relativePath = null){
		$file = str_replace('\\', '/', $file);
		if (isset(static::$registeredTempates[$file])) {
			return $file;
		}

		if (str_starts_with($file, '/')) {
			$path = static::$currentTemplatesRoot . $file;
		} else {
			if ($relativePath === null) {
				$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
				$relativePath = dirname($trace[1]['file'] ?? $trace[0]['file']);
			}
			$path = str_replace('\\', '/', static::getAbsolutePath($relativePath . '/' . $file));
		}

		if (!isset(static::$registeredTempates[$path])) {
			throw new Exception("Не удалось найти файл шаблона " . $path);
		}
		return $path;
	}

	public static function render($template, $params = [], ?string $relativePath = null, string $defaultLayout = '/main.html'){
		if (!str_ends_with($template, '.html')) {
			$template .= '.html';
		}
		$path = static::getTemplateByFile($template, $relativePath);
		return static::compileAndRunTemplate($path, true, $params, $defaultLayout);
	}

	public static function partial($template, $params = [], ?string $relativePath = null){
		if (!str_ends_with($template, '.html')) {
			$template .= '.html';
		}
		$path = static::getTemplateByFile($template, $relativePath);
		return static::compileAndRunTemplate($path, false, $params);
	}

	//Принимает имя файла (main.html или wrapper.html) и возвращает массив из двух элементов: первая и вторая половинка
	public static function getLayoutRecursive($template, $relativePath=null){
		//Первым делом определяем, какой именно файл будет взят в качестве истояника
		$result_template = View::getTemplateByFile($template, relativePath: $relativePath);


		$result_template_contents =  file_get_contents($result_template);
		//Проверяем, включает ли $result_template упоминание директивы компилятора #LAYOUT
		$matches=[];
		$relativePath=dirname($result_template);
		preg_match_all(static::LAYOUT_TEMPLATE,$result_template_contents, $matches);
		if(isset($matches[1][0])){
			$layout = $matches[1][0];

			if(substr($layout, -5) !== '.html'){
				$layout = $layout . '.html';
			}

			//На данный момент мы знаем, что к файлу надо прицепить начало и конец другого файла, который описан в layout;
			$parts = static::getLayoutRecursive($layout, $relativePath);
			//типа получили
			$begin = $parts[0];
			$end = $parts[1];
		}else{
			$begin = '';
			$end = '';
		}

		$parts = explode('#CONTENT#', $result_template_contents,2);
		if(count($parts)==1){
			$parts[1] = '';
		}
		$parts[0] = $begin . $parts[0];
		$parts[1] =  $parts[1] . $end;
		return $parts;
	}

	public static function compileAndRunTemplate($template, $isFull, $params = [], string $defaultLayout = '/main.html'){
		$directory = dirname($template);
		$key = ($isFull ? 'FULL#' . $defaultLayout . '#' : 'PART#') . $template;

		if (!isset(static::$compiledTemplatesRegistry[$key])) {
			$source = file_get_contents($template);
			if ($isFull) {
				preg_match(static::LAYOUT_TEMPLATE, $source, $matches);
				[$before, $after] = static::getLayoutRecursive($matches[1] ?? $defaultLayout, $directory);
				$source = $before . $source . $after;
			}

			$php = static::compileTemplateStringtoPHPString($source, $directory);
			static::$compiledTemplatesRegistry[$key] = eval(
				'return static function ($viewTemplateParams, $d, $currentTemplateDirectory) {'
				. '$__viewScope = []; $__viewAliases = [];'
				. 'if ($d) { $__viewScope =& $d->locals; }'
				. 'extract($viewTemplateParams, EXTR_SKIP); ?>' . $php . '<?php };'
			);
		}

		// A standalone view needs no application unless the template uses $d.
		$app = class_exists(ElveneekCore::class, false) ? (ElveneekCore::$instance ?? null) : null;
		$level = ob_get_level();
		ob_start();
		try {
			$result = static::$compiledTemplatesRegistry[$key]($params, $app ?: null, $directory);
			return $result ?? ob_get_contents();
		} finally {
			while (ob_get_level() > $level) {
				ob_end_clean();
			}
		}
	}

	public static function readPath(mixed $value, string ...$parts): mixed
	{
		foreach ($parts as $part) {
			if (is_object($value)) {
				// Lazy models may resolve a property in __get even when __isset is false.
				$value = method_exists($value, '__get') ? $value->$part : ($value->$part ?? null);
			} else {
				$value = $value[$part] ?? null;
			}
		}
		return $value;
	}

	/**
	 * Only the bindings owned by this loop are temporary. Keep other changes to d().
	 * The generator's finally runs on exhaustion, break, return and exceptions.
	 */
	public static function iterate(mixed $items, array &$scope, ?string $alias, bool $legacy): Generator
	{
		if (is_string($items)) {
			$items = [$items];
		}
		if ($items === null) {
			return;
		}

		$bindings = ['this' => true, 'key' => true, 'override' => true];
		if ($alias !== null) {
			$bindings[$alias] = true;
		}
		$saved = array_intersect_key($scope, $bindings);
		try {
			foreach ($items as $key => $item) {
				if ($legacy && is_string($item)) {
					echo $item;
					continue;
				}

				$scope['key'] = $key;
				$scope['this'] = $item;
				if ($alias !== null) {
					$scope[$alias] = $item;
				}

				$override = $legacy && is_object($item) ? ($item->override ?? '') : '';
				$scope['override'] = $override;
				if (is_string($override) && $override !== '') {
					echo d()->$override();
					continue;
				}

				yield $item;
			}
		} finally {
			foreach ($bindings as $name => $_) {
				if (array_key_exists($name, $saved)) {
					$scope[$name] = $saved[$name];
				} else {
					unset($scope[$name]);
				}
			}
		}
	}

	public static function compile_advanced_chain($arr){

		$str='';
		foreach($arr as $key=>$value){
			if($key==0){
				$str = '$_c_tmp=$d->'.$value.'';
			}else{
				$str = '$_c_tmp=(is_object('.$str.')?$_c_tmp->'.$value.':$_c_tmp["'.$value.'"])';
			}

		}
		return $str;

	}

	public static function compileFileToPHPString($template, ?string $currentFileDirectory = null){
		return static::compileTemplateStringtoPHPString(file_get_contents($template), $currentFileDirectory);
	}

	public static function compileTemplateStringtoPHPString($_str, ?string $currentFileDirectory = null){
		$_str = str_replace(["\r\n", "\r"], "\n", $_str);
		$_str = preg_replace('~\{\*.*?\*\}~s', '', $_str);
		$compiler = new \Elveneek\ViewCompiler();
		return $compiler->compile($_str, static::$directives, static fn ($html) =>
			static::compileMarkup($html, $compiler, $currentFileDirectory)
		);
	}

	private static function compileMarkup(string $_str, \Elveneek\ViewCompiler $compiler, ?string $currentFileDirectory): string {
		$_str = preg_replace(static::$template_patterns, static::$template_replacements, $_str);
		$_str = $compiler->compileTags($_str);

		// Legacy filters with extra arguments.
		$_str = preg_replace('#{\.(.*?)}#', '{this.$1}', $_str);
		$_str = preg_replace_callback( "#\{((?:[a-z0-9_]+\.)*[a-z0-9_]+)((?:\|.*?)+)}#mui", function($matches){
			//d()->matches = ($matches);
			$string = $matches[1]; //user.comments.title

			$substrings = explode('.',$string);


			$result = '  '.View::compile_advanced_chain($substrings);


			$functions = $matches[2]; //|h|title|htmlspecialchars
			$substrings = (explode('|',$functions));
			array_shift($substrings);
			$result = '<?php print  ' . array_reduce($substrings, function($all, $item){

				preg_match('#([a-z0-9_]+)(\s+.*)?#',$item,$m);
				if(!isset($m[2])){
					if ($m[1] === 'h') {
						return "htmlspecialchars((string) ($all), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')";
					}
					return '$d->'.$m[1].'('. $all .')';
				}else{

					$attr_params = $m[2]; //'50', '100' '200' user="10"   ===>   '50', '100', '200', 'user'=>"10"

					$attr_params = preg_replace('#\s+=\s+\\\'(.*?)\\\'#',' => \'$1\' ',$attr_params);
					$attr_params = preg_replace('#\s+=\s+\\"(.*?)\\"#',' => "$1" ',$attr_params);
					$attr_params = preg_replace('#([\s\$a-zA-Z0-9\\"\\\']+)=\s([\s\$a-zA-Z0-9\\"\\\']+)#','$1=>$2',$attr_params);
					$attr_params = preg_replace('#\s+([a-z0-9_]+?)\s*=>#',' \'$1\' => ',$attr_params);
					return '$d->'.$m[1].'(array('. $all .', '. $attr_params .'))';
				}

			}, $result) .  ' ; ?>';

			return $result;
		}, $_str);



		$_str = preg_replace_callback( "/{{([#a-zA-Z0-9_]+)\s+(.*?)\}}/mui", function($matches){
			//file_put_contents('1.txt',json_encode($matches));
			$attr_params = ' '.$matches[2];
			$attr_params = preg_replace('#\s+=\s+\\\'(.*?)\\\'#',' => \'$1\' ',$attr_params);
			$attr_params = preg_replace('#\s+=\s+\\"(.*?)\\"#',' => "$1" ',$attr_params);
			$attr_params = preg_replace('#([\s\$a-zA-Z0-9\\"\\\']+)=\s([\s\$a-zA-Z0-9\\"\\\']+)#','$1=>$2',$attr_params);
			$attr_params = preg_replace('#\s+([a-z0-9_]+?)\s*=>#',' \'$1\' => ',$attr_params);
			return '<?php print $d->'.$matches[1].'( array(array('.$attr_params.')));?>';

		}, $_str);

		//Итоговые замены

		#/routes/1.html#
		$_str = preg_replace_callback( "|#INCLUDE ([A-Za-z0-9_\-\/]+\.html)\r?[\n]?|mui", function($matches)use($currentFileDirectory){
			//d()->matches = ($matches);
			$template = $matches[1]; //user.comments.title

			$path = View::getTemplateByFile($template, $currentFileDirectory);
			$result_template = View::compileFileToPHPString($path, currentFileDirectory: dirname($path));


			return  $result_template ;
		}, $_str);

		return $_str;
	}
}
