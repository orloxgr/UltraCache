/* Native lifecycle observation for verified comparison frames only. */
(function(){
    'use strict';
    if(!window.ultracacheFrontendObservationConfig||window.ultracacheFrontendObservationConfig.enabled!==true
        ||window[Symbol.for('ultracache.frontendObservation')])return;
    var errorCount=0,resourceErrors=0,metrics={lcpMs:null,cls:null,blockingMs:null},performanceObservers=[];
    window.addEventListener('error',function(event){
        if(event.target===window)errorCount++;
        else if(event.target&&['script','link','img','audio','video','source','iframe'].includes(event.target.localName))resourceErrors++;
    },true);
    window.addEventListener('unhandledrejection',function(){errorCount++;});
    function observe(type,callback){
        if(!window.PerformanceObserver||!PerformanceObserver.supportedEntryTypes.includes(type))return false;
        var observer=new PerformanceObserver(function(records){records.getEntries().forEach(callback);});
        observer.observe({type:type,buffered:true});performanceObservers.push({observer:observer,callback:callback});return true;
    }
    observe('largest-contentful-paint',function(entry){metrics.lcpMs=entry.startTime;});
    var sessionStart=0,sessionEnd=0,sessionValue=0;
    if(observe('layout-shift',function(entry){
        if(entry.hadRecentInput)return;
        // These are the native CLS session boundaries, not scan deadlines.
        if(entry.startTime-sessionEnd>1000||entry.startTime-sessionStart>5000){sessionStart=entry.startTime;sessionValue=0;}
        sessionEnd=entry.startTime;sessionValue+=entry.value;metrics.cls=Math.max(metrics.cls||0,sessionValue);
    }))metrics.cls=0;
    if(observe('longtask',function(entry){metrics.blockingMs+=(Math.max(0,entry.duration-50));}))metrics.blockingMs=0;
    var states=new WeakMap(),waiting=new Map(),roots=new Set(),requests=new Set(),requestWaiters=[],requestTotal=0,continuingRequests=0;
    // Native blocking CSS can finish before the first executable script. Its
    // initial nodes are settled when the document's native load has completed;
    // runtime-created links still require their own captured load/error event.
    var initialLinks=new WeakSet(document.querySelectorAll('link[rel~="stylesheet"]'));
    function beginRequest(kind,url){var entry={kind:kind,url:url,started:performance.now()};requests.add(entry);requestTotal++;return entry;}
    function finishRequest(entry){if(!requests.delete(entry))return;if(!requests.size)requestWaiters.splice(0).forEach(function(resolve){resolve();});}
    var nativeSend=XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send=function(){
        var xhr=this,entry=beginRequest('xhr','');function finished(){if(xhr.status>=400)resourceErrors++;finishRequest(entry);}
        xhr.addEventListener('loadend',finished,{once:true});
        try{return Reflect.apply(nativeSend,xhr,arguments);}catch(error){xhr.removeEventListener('loadend',finished);finishRequest(entry);throw error;}
    };
    if(window.fetch&&window.PerformanceObserver){
        var resourceObserver=new PerformanceObserver(function(records){records.getEntries().forEach(function(resource){
            if(resource.initiatorType!=='fetch')return;
            var entry=Array.from(requests).find(function(entry){return entry.kind==='fetch'&&resource.startTime>=entry.started&&(resource.name===entry.url||resource.name===entry.finalUrl);});
            if(entry)finishRequest(entry);
        });});
        resourceObserver.observe({type:'resource',buffered:true});
        var nativeFetch=window.fetch;
        window.fetch=function(input){
            var url='',raw=typeof input==='string'?input:(input instanceof URL?input.href:(input instanceof Request?input.url:''));
            try{if(raw)url=new URL(raw,document.baseURI).href;}catch(error){}
            var entry=beginRequest('fetch',url),result;
            try{result=Reflect.apply(nativeFetch,this,arguments);}catch(error){finishRequest(entry);throw error;}
            return result.then(function(response){
                entry.finalUrl=response.url;
                if(response.status>=400)resourceErrors++;
                // An explicit event stream has no completion to await. It is
                // reported as continuing application activity, never timed out.
                if((response.headers.get('content-type')||'').split(';')[0].trim().toLowerCase()==='text/event-stream'){continuingRequests++;finishRequest(entry);}
                return response;
            },function(error){finishRequest(entry);throw error;});
        };
    }
    function link(node){return node&&node.localName==='link'&&node.relList.contains('stylesheet');}
    function settled(event){
        var node=event.target;if(!node||node.localName!=='link')return;
        var state={href:node.href,error:event.type==='error'};states.set(node,state);
        var pending=waiting.get(node);if(pending){waiting.delete(node);pending(state);}
    }
    var mutations=new MutationObserver(function(){waiting.forEach(function(resolve,node){
        if(!node.isConnected||!link(node)||node.disabled||!node.getAttribute('href')||!node.getAttribute('href').trim()){waiting.delete(node);resolve({href:node.href,removed:true});}
    });});
    function watch(root){if(roots.has(root))return;roots.add(root);root.addEventListener('load',settled,true);root.addEventListener('error',settled,true);mutations.observe(root,{childList:true,subtree:true,attributes:true,attributeFilter:['href','rel','disabled']});}
    function discover(root){
        watch(root);root.querySelectorAll('*').forEach(function(node){
            var registry=document[Symbol.for('ultracache.critical.shadowRoots')],child=node.shadowRoot||(registry&&registry.get(node));if(child)discover(child);
        });
    }
    watch(document);
    document.addEventListener('ultracache-critical-shadow',function(event){if(event.detail&&event.detail.host)discover(event.detail);});
    var observation={
        metrics:function(){
            performanceObservers.forEach(function(item){item.observer.takeRecords().forEach(item.callback);});
            var httpErrors=performance.getEntriesByType('resource').filter(function(entry){return entry.responseStatus>=400;}).length;
            return Object.assign({errorCount:errorCount,resourceErrors:resourceErrors+httpErrors,
                fcpMs:performance.getEntriesByName('first-contentful-paint')[0]?.startTime??null},metrics);
        },
        requests:function(){return requests.size;},
        requestTotal:function(){return requestTotal;},
        continuingRequests:function(){return continuingRequests;},
        waitForRequests:function(){return requests.size?new Promise(function(resolve){requestWaiters.push(resolve);}):Promise.resolve();},
        links:function(){discover(document);return Array.from(roots).flatMap(function(root){return Array.from(root.querySelectorAll('link[rel~="stylesheet"]')).filter(function(node){return node.isConnected&&!node.disabled&&node.getAttribute('href')&&node.getAttribute('href').trim();});});},
        wait:function(node){
            var state=states.get(node);
            if(state&&state.href===node.href)return Promise.resolve(state);
            if(initialLinks.has(node)&&document.readyState==='complete')return Promise.resolve({href:node.href,error:!node.sheet});
            // A pre-existing shadow tree can expose an already parsed sheet.
            if(node.getRootNode()!==document&&node.sheet)return Promise.resolve({href:node.href,error:false});
            if(!node.isConnected||node.disabled)return Promise.resolve({href:node.href,removed:true});
            return new Promise(function(resolve){waiting.set(node,resolve);});
        }
    };
    window[Symbol.for('ultracache.frontendObservation')]=observation;
    window[Symbol.for('ultracache.critical.stylesheetCompletion')]=observation;
})();
