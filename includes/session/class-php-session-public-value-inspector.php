<?php
/** Bounded source facts for a public presentation value, never cache admission. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_PHP_Session_Public_Value_Inspector
{
    /** Recognize an actual menu_id expression built from one local random integer. */
    public static function menu_identifier(string $source, int $line, string $value): ?array
    {
        try { $raw = token_get_all($source, TOKEN_PARSE); }
        catch (ParseError $failure) { return null; }
        $tokens = array(); $at = 1;
        foreach ($raw as $token) {
            $kind = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;
            $where = is_array($token) ? $token[2] : $at;
            $at = $where + substr_count($text,"\n");
            if (in_array($kind,array(T_COMMENT,T_DOC_COMMENT,T_WHITESPACE,T_INLINE_HTML,T_OPEN_TAG,T_CLOSE_TAG),true)) { continue; }
            // This is deliberately a local, public random expression. Unknown
            // identity/state/evaluation or namespace resolution is not evidence.
            if ($text==='$' || in_array($kind,array(T_NAMESPACE,T_USE,T_EVAL,T_DOLLAR_OPEN_CURLY_BRACES,T_CURLY_OPEN),true)
                || ($kind === T_VARIABLE && in_array($text,array('$_SESSION','$_COOKIE','$_REQUEST','$_GET','$_POST','$GLOBALS'),true))
                || ($kind === T_STRING && preg_match('/\Asession_/i',$text))) { return null; }
            $tokens[] = array('text'=>$text,'kind'=>$kind,'line'=>$where);
        }
        $call = null; $finish = null;
        foreach ($tokens as $i=>$token) {
            if ($token['line'] !== $line || !in_array($token['kind'],array(T_STRING,T_NAME_FULLY_QUALIFIED),true)
                || strtolower(ltrim($token['text'],'\\')) !== 'wp_nav_menu' || ($tokens[$i+1]['text']??'') !== '('
                || in_array($tokens[$i-1]['text']??'',array('->','?->','::','function'),true)) { continue; }
            if ($call !== null) { return null; }
            $call=$i; $depth=0;
            for ($j=$i+1;$j<count($tokens);$j++) {
                if ($tokens[$j]['text']==='(') { $depth++; }
                elseif ($tokens[$j]['text']===')' && --$depth===0) { $finish=$j; break; }
            }
        }
        if ($call===null || $finish===null) { return null; }
        $expression=null; $references=array();
        foreach ($tokens as $i=>$token) {
            if (self::literal($token) !== 'menu_id' || ($tokens[$i+1]['text']??'') !== '=>') { continue; }
            $start=$i+2; $prefix='';
            $literal=self::literal($tokens[$start]??array());
            if ($literal!==null && ($tokens[$start+1]['text']??'')==='.') { $prefix=$literal; $start+=2; }
            if (($tokens[$start]['kind']??null)!==T_VARIABLE
                || !in_array($tokens[$start+1]['text']??'',array(',',')',']'),true)) { continue; }
            $references[$tokens[$start]['text']][]=$start;
            if ($i>$call && $i<$finish) {
                if ($expression!==null) { return null; }
                $expression=array('variable'=>$tokens[$start]['text'],'prefix'=>$prefix);
            }
        }
        if ($expression===null) { return null; }
        $variable=$expression['variable']; $assignments=array();
        foreach ($tokens as $i=>$token) {
            if ($token['kind']!==T_VARIABLE || $token['text']!==$variable) { continue; }
            if (in_array($i,$references[$variable]??array(),true)) { continue; }
            if (($tokens[$i+1]['text']??'')!=='=' || !in_array($tokens[$i+2]['kind']??null,array(T_STRING,T_NAME_FULLY_QUALIFIED),true)
                || ($tokens[$i+3]['text']??'')!=='(' || ($tokens[$i+5]['text']??'')!==','
                || ($tokens[$i+7]['text']??'')!==')' || ($tokens[$i+8]['text']??'')!==';') { return null; }
            $function=strtolower(ltrim($tokens[$i+2]['text'],'\\'));
            if (!in_array($function,array('wp_rand','random_int','rand','mt_rand'),true)) { return null; }
            $min=$tokens[$i+4]['text']??''; $max=$tokens[$i+6]['text']??'';
            if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$min) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$max)
                || (string)(int)$min!==$min || (string)(int)$max!==$max || $i>$call) { return null; }
            $assignments[]=array('function'=>$function,'min'=>min((int)$min,(int)$max),'max'=>max((int)$min,(int)$max));
        }
        if (count($assignments)!==1) { return null; }
        $recipe=$assignments[0]; $prefix=$expression['prefix'];
        if (!str_starts_with($value,$prefix)) { return null; }
        $number=substr($value,strlen($prefix));
        if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$number) || (string)(int)$number!==$number
            || (int)$number<$recipe['min'] || (int)$number>$recipe['max']) { return null; }
        return array('function'=>$recipe['function'],'sourceHash'=>hash('sha256',$source),
            'recipeHash'=>hash('sha256',serialize(array($line,$prefix,$recipe))));
    }

    /** An observed provider method emits this exact hidden field from native time(). */
    public static function clock_field(string $source, int $start, int $end, string $field): ?array
    {
        try { $raw=token_get_all($source,TOKEN_PARSE); }
        catch (ParseError $failure) { return null; }
        $tokens=array();$at=1;
        foreach($raw as $token){
            $kind=is_array($token)?$token[0]:null;$text=is_array($token)?$token[1]:$token;
            $where=is_array($token)?$token[2]:$at;$at=$where+substr_count($text,"\n");
            if($kind===T_NAMESPACE||$kind===T_USE){return null;}
            if($where<$start||$where>$end||in_array($kind,array(T_COMMENT,T_DOC_COMMENT,T_WHITESPACE),true)){continue;}
            $tokens[]=array('kind'=>$kind,'text'=>$text);
        }
        $matches=0;
        foreach($tokens as $i=>$token){
            $literal=self::literal($token);
            if($literal===null||!preg_match('/\A<input\s+type="hidden"\s+name="'.preg_quote($field,'/').'"\s+value="\z/D',$literal)){continue;}
            if(($tokens[$i+1]['text']??'')!=='.'||strtolower(ltrim($tokens[$i+2]['text']??'','\\'))!=='time'
                ||!in_array($tokens[$i+2]['kind']??null,array(T_STRING,T_NAME_FULLY_QUALIFIED),true)
                ||($tokens[$i+3]['text']??'')!=='('||($tokens[$i+4]['text']??'')!==')'
                ||($tokens[$i+5]['text']??'')!=='.'||!preg_match('/\A"\s*\/?>\z/D',self::literal($tokens[$i+6]??array())??'')){continue;}
            $matches++;
        }
        return $matches===1?array('sourceHash'=>hash('sha256',$source),
            'recipeHash'=>hash('sha256',serialize(array($start,$end,$field,'native-time-hidden-field')))):null;
    }

    private static function literal(array $token): ?string
    {
        if (($token['kind']??null)!==T_CONSTANT_ENCAPSED_STRING) { return null; }
        $text=$token['text']; $inner=substr($text,1,-1);
        return $text[0]==="'" ? str_replace(array("\\'","\\\\"),array("'","\\"),$inner) : stripcslashes($inner);
    }
}
