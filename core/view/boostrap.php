<?php

		View::directive('fields', new \Elveneek\FieldsCompiler());

		
		
		//Объявление template patterns
		
		
			// Массив для шаблонизатора
		
		//Первым делом убираем директивы компилятора
		View::$template_patterns[]=View::LAYOUT_TEMPLATE_WITH_NEWLINE ;
		View::$template_replacements[]='';
		 
		 
		// @ print 2+2;
		View::$template_patterns[]='#^\s*@((?!import|page|namespace|charset|media|font-face|keyframes|-webkit|-moz-|-ms-|-o-|region|supports|document).+)$#mui';
		View::$template_replacements[]='<?php $1; ?>';

		
		View::$template_patterns[]='/<tree\s+(.*)>/';
		View::$template_replacements[]='<?php 
		$passed_tree_elements = array();
		$child_branch_name = "$1";
		$call_stack = array();
		$last_next = true;
		d()->level = 0;
		while (true) {
			if(is_object(d()->this)){
				$is_valid = d()->this->valid();
			}else{
				break;
			}
			if($is_valid){
				if(isset($passed_tree_elements[d()->this["id"]])){
					break;
				}
				$passed_tree_elements[d()->this["id"]]=true;
			?>';

				
		View::$template_patterns[]='/<\/tree>/' ;
		View::$template_replacements[]='<?php 
											
			 }
			
			if( isset( d()->this[$child_branch_name]) && count(d()->this[$child_branch_name])>0){
				$call_stack[] = d()->this;
				d()->this = d()->this[$child_branch_name];
				d()->level++;
				continue;
			}else{
				if(is_object(d()->this)){
					if(!d()->this->valid()){
						if( count($call_stack)>0){
							d()->this = array_pop($call_stack);
							d()->level--;
							d()->this->next();
							continue;
						}else {
							break;
						}
					}else{
						d()->this->next();
					}
					continue 1;
				}else{
 					break;
				}
			}
		} ?>';
 

		View::$template_patterns[]='#\{{([\\\\a-zA-Z0-9_/]+\.html)}}#';
		View::$template_replacements[]='<'.'?php print View::partial("$1", relativePath: $currentTemplateDirectory); ?'.'>';

 
		// {{helper param}}
		View::$template_patterns[]='/\{{([#a-zA-Z0-9_]+)\s+([a-zA-Z0-9_]+)\}}/';
		View::$template_replacements[]= '<'.'?php print $d->$1(array(d()->$2));  ?'.'>';
	
 

		// {"userlist"|t}
		View::$template_patterns[]='/\{\"(.+?)\"\|([a-zA-Z0-9_]+)\}/';
		View::$template_replacements[]='<'.'?php print $2("$1"); ?'.'>'; 

		// {{/form}}
		View::$template_patterns[]='/\{{\/([a-zA-Z0-9_]+)\}}/';
		View::$template_replacements[]='</$1>';//Синтаксический сахар

		
		// {=url(0)}
		View::$template_patterns[]='/\{=(.+)\}/';
		View::$template_replacements[]='<'.'?php print  $1; ?'.'>';
