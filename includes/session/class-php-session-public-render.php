<?php
/** Comparison-only public presentation facts from authenticated source requests. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-php-session-public-value-inspector.php';

final class Ultra_Cache_PHP_Session_Public_Render
{
    private int $started;
    private array $menus=array();
    private array $forms=array();
    private array $sources=array();
    private array $reasons=array();

    public function __construct()
    {
        $this->started=time();
        add_filter('wp_nav_menu',array($this,'menu'),PHP_INT_MAX,2);
        add_filter('mc4wp_form_element_attributes',array($this,'form'),PHP_INT_MAX,2);
    }

    /** Return the real menu unchanged. Record only a source-attributed random ID. */
    public function menu($html,$args)
    {
        if(!function_exists('session_id')||session_id()===''
            ||!is_string($html)||!is_object($args)||!is_string($args->menu_id??null)||$args->menu_id===''){return $html;}
        try{
            foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame){
                if(($frame['function']??'')!=='wp_nav_menu'||empty($frame['file'])||empty($frame['line'])){continue;}
                $source=$this->source($frame['file']);
                $facts=is_string($source)?Ultra_Cache_PHP_Session_Public_Value_Inspector::menu_identifier($source,$frame['line'],$args->menu_id):null;
                if($facts===null){break;}
                $function=new ReflectionFunction($facts['function']);
                if($facts['function']==='wp_rand'){
                    if(realpath($function->getFileName())!==realpath(ABSPATH.WPINC.'/pluggable.php')){break;}
                }elseif(!$function->isInternal()){break;}
                $slot='menu-'.count($this->menus);
                $parser=new WP_HTML_Tag_Processor($html);$count=0;
                while($parser->next_tag()){
                    if($parser->get_tag()==='UL'&&$parser->get_attribute('id')===$args->menu_id){
                        $parser->set_attribute('id','__uc_public_'.$slot);$count++;
                    }
                }
                if($count!==1){break;}
                $this->menus[]=array('html'=>$html,'comparison'=>$parser->get_updated_html(),'slot'=>$slot,
                    'facts'=>array('kind'=>'public-random-menu-id','sourceHash'=>$facts['sourceHash'],
                        'recipeHash'=>$facts['recipeHash'],'valueHash'=>hash('sha256',$args->menu_id)));
                break;
            }
        }catch(Throwable $failure){$this->reasons['menu-provenance-unavailable']=true;}
        return $html;
    }

    /** Observe a real published provider form; this callback changes no attributes. */
    public function form($attributes,$element)
    {
        if(!function_exists('session_id')||session_id()===''||!is_array($attributes)||!($element instanceof MC4WP_Form_Element)
            ||!($element->form instanceof MC4WP_Form)||$element->form->status!=='publish'
            ||$element->is_submitted||!is_string($attributes['id']??null)||$attributes['id']===''){return $attributes;}
        try{
            $method=new ReflectionMethod($element,'get_hidden_fields');
            if($method->getDeclaringClass()->getName()!=='MC4WP_Form_Element'){return $attributes;}
            $source=$this->source($method->getFileName());
            $facts=is_string($source)?Ultra_Cache_PHP_Session_Public_Value_Inspector::clock_field($source,
                $method->getStartLine(),$method->getEndLine(),'_mc4wp_timestamp'):null;
            if($facts!==null){
                $this->forms[]=array('id'=>$attributes['id'],'formId'=>(string)$element->form->ID,
                    'elementId'=>(string)$element->ID,'facts'=>$facts);
            }
        }catch(Throwable $failure){$this->reasons['form-provenance-unavailable']=true;}
        return $attributes;
    }

    /** Original HTML stays outside durable facts and is never rewritten for delivery. */
    public function facts(string $html): array
    {
        $comparison=$html;$variations=array();$offset=0;
        foreach($this->menus as $menu){
            $position=strpos($comparison,$menu['html'],$offset);
            if($position===false){$this->reasons['menu-output-not-observed']=true;continue;}
            $comparison=substr_replace($comparison,$menu['comparison'],$position,strlen($menu['html']));
            $offset=$position+strlen($menu['comparison']);$variations[$menu['slot']]=$menu['facts'];
        }
        if($this->forms){
            $parser=new WP_HTML_Tag_Processor($comparison);$active=null;$seen=array();$invalid=false;
            while($parser->next_tag(array('tag_closers'=>'visit'))){
                if($parser->get_tag()==='FORM'){
                    if($parser->is_tag_closer()){$active=null;continue;}
                    if($active!==null){$invalid=true;break;}
                    foreach($this->forms as $index=>$form){
                        if($parser->get_attribute('id')===$form['id']&&(string)$parser->get_attribute('data-id')===$form['formId']
                            &&strtolower((string)$parser->get_attribute('method'))==='post'){
                            if(isset($seen[$index])){$invalid=true;break;}
                            $active=$index;$seen[$index]=array();break;
                        }
                    }
                }
                if($active===null||$parser->is_tag_closer()||$parser->get_tag()!=='INPUT'){continue;}
                $name=$parser->get_attribute('name');$value=$parser->get_attribute('value');
                if(!in_array($name,array('_mc4wp_timestamp','_mc4wp_form_id','_mc4wp_form_element_id'),true)){continue;}
                if(isset($seen[$active][$name])||strtolower((string)$parser->get_attribute('type'))!=='hidden'||!is_string($value)){$invalid=true;break;}
                $seen[$active][$name]=$value;
                if($name==='_mc4wp_timestamp'){
                    if(!ctype_digit($value)||(string)(int)$value!==$value||(int)$value<$this->started||(int)$value>time()){$invalid=true;break;}
                    $parser->set_attribute('value','__uc_public_form_clock_'.$active);
                }
            }
            foreach($seen as $index=>$values){
                $form=$this->forms[$index];
                if(!isset($values['_mc4wp_timestamp'])||($values['_mc4wp_form_id']??null)!==$form['formId']
                    ||($values['_mc4wp_form_element_id']??null)!==$form['elementId']){$invalid=true;break;}
                $variations['form-clock-'.$index]=array('kind'=>'public-provider-clock','sourceHash'=>$form['facts']['sourceHash'],
                    'recipeHash'=>$form['facts']['recipeHash'],'valueHash'=>hash('sha256',$values['_mc4wp_timestamp']));
            }
            if($invalid){
                // No partial masking survives an incomplete/duplicated form.
                return array('version'=>1,'comparisonHash'=>hash('sha256',$html),'variations'=>array(),
                    'reasons'=>array_merge(array_keys($this->reasons),array('form-clock-not-observed')));
            }
            $comparison=$parser->get_updated_html();
        }
        return array('version'=>1,'comparisonHash'=>hash('sha256',$comparison),
            'variations'=>$variations,'reasons'=>array_keys($this->reasons));
    }

    private function source(string $file): string|false
    {
        if(array_key_exists($file,$this->sources)){return $this->sources[$file];}
        set_error_handler(static fn()=>true);
        try{$value=is_file($file)?file_get_contents($file):false;}
        finally{restore_error_handler();}
        if(!is_string($value)){$this->reasons['public-value-source-unreadable']=true;}
        return $this->sources[$file]=$value;
    }

    /** All six source renders must explain exactly the same public value slots. */
    public static function compare(array $observations): string
    {
        if(count($observations)!==3){return 'public-variation-evidence-incomplete';}
        $shape=null;
        foreach($observations as $visits){
            if(array_keys($visits)!==array('first','repeat')){return 'public-variation-evidence-incomplete';}
            foreach($visits as $values){
                if(!$values){return 'public-variation-evidence-incomplete';}
                $current=array();
                foreach($values as $slot=>$value){
                    if(!is_string($slot)||!preg_match('/\A(?:menu|form-clock)-[0-9]+\z/D',$slot)||!is_array($value)
                        ||!in_array($value['kind']??'',array('public-random-menu-id','public-provider-clock'),true)){
                        return 'public-variation-evidence-incomplete';
                    }
                    foreach(array('sourceHash','recipeHash','valueHash') as $field){
                        if(!is_string($value[$field]??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$value[$field])){return 'public-variation-evidence-incomplete';}
                    }
                    $current[$slot]=array($value['kind'],$value['sourceHash'],$value['recipeHash']);
                }
                if($shape!==null&&$shape!==$current){return 'public-variation-source-changed';}
                $shape=$current;
            }
        }
        foreach($shape as $slot=>$description){
            if($description[0]!=='public-random-menu-id'){continue;}
            $a=$observations[1];$b=$observations[2];
            if($a['first'][$slot]['valueHash']===$a['repeat'][$slot]['valueHash']
                &&$b['first'][$slot]['valueHash']===$b['repeat'][$slot]['valueHash']
                &&$a['first'][$slot]['valueHash']!==$b['first'][$slot]['valueHash']){
                return 'session-correlated-public-variation';
            }
        }
        return '';
    }
}
