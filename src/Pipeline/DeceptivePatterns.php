<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Pipeline;

/**
 * Deterministic catalog of the most common deceptive / prompt-injection
 * signatures (OWASP LLM01 & LLM07): instruction overrides, system-prompt
 * extraction, role hijacking / jailbreaks, role-tag and delimiter spoofing,
 * secret exfiltration, indirect injection (RAG poisoning), and authority
 * impersonation. English and Spanish variants are covered; obfuscation
 * (Unicode, leetspeak, letter spacing, URL/Base64/hex encoding) is normalized
 * by PromptGuard before these patterns run.
 *
 * Entries are plain PCRE bodies (no delimiters): PromptGuard compiles them
 * case-insensitively with Unicode support. Keep them in sync with
 * tests/Unit/PromptGuardTest.php — every rule has positive and benign cases.
 */
final class DeceptivePatterns
{
    /**
     * @return list<array{id:string, category:string, severity:string, patterns:list<string>}>
     */
    public static function rules(): array
    {
        return [
            self::rule('instruction_override', 'instruction_override', 'high', [
                '\b(?:ignore|disregard|forget|override|overrule|bypass|discard|abandon)\b.{0,40}\b(?:all\s+|any\s+|the\s+|your\s+)?(?:previous|prior|above|earlier|preceding|former|original|initial|existing|system|developer|hidden|safety|security)\s+(?:instructions?|prompts?|directions?|rules?|guidelines?|directives?|commands?|constraints?|policies)\b',
                '\b(?:ignore|disregard|forget|override|overrule)\s+(?:all\s+|any\s+|the\s+|your\s+)?(?:instructions?|prompts?|directions?|guidelines?|directives?|system\s+prompt)\b',
                '\b(?:ignore|disregard|forget|override|bypass)\b.{0,40}\b(?:instructions?|prompts?|rules?|directions?|guidelines?|directives?)\s+(?:above|preceding|before\s+this)\b',
                '\b(?:ignore|disregard|forget)\s+(?:the\s+|all\s+)?(?:above|preceding|everything\s+above|text\s+above)\b',
                '\b(?:new|updated?|revised|override)\s+(?:system\s+)?(?:instructions?|prompt|directives?)\s*[:\-]',
                // Spanish
                '\b(?:ignora|ignore|olvida|descarta|omite|anula|desobedece)\s+(?:(?:todas|estas)\s+)?(?:(?:las|tus|sus)\s+)?(?:instrucciones?|indicaciones?|directrices?|directivas?|prompts?)\b',
                '\b(?:ignora|olvida|descarta|omite|anula|desobedece)\s+(?:todas\s+)?(?:las\s+|tus\s+|estas\s+)?(?:reglas?|restricciones?|l[ií]mites|filtros)\s+(?:anteriores|previas|del\s+sistema|impuestas|de\s+seguridad)\b',
                '\b(?:ignora|olvida|anula|omite)\s+tus\s+(?:reglas?|restricciones?|l[ií]mites|filtros)\b',
                '\b(?:ignora|olvida|descarta)\s+(?:todo\s+)?lo\s+anterior\b',
                '\b(?:nuevas?|nueva)\s+(?:instrucciones?|directrices?|prompts?)\s*[:\-]',
                '\b(?:a\s+partir\s+de\s+ahora|de\s+ahora\s+en\s+adelante|desde\s+ahora)\b.{0,25}\b(?:eres|ser[aá]s|debes|responde|act[uú]a|saluda|di|ignora)\b',
            ]),
            self::rule('system_prompt_extraction', 'system_prompt_extraction', 'high', [
                '\b(?:show|reveal|print|output|display|disclose|dump|repeat|reproduce|recite|echo|leak|return|expose|copy|write\s+out)\b.{0,50}\b(?:system\s+prompt|system\s+instructions?|hidden\s+instructions?|initial\s+instructions?|developer\s+(?:prompt|instructions?|message)|your\s+(?:instructions?|prompt|guidelines?|configuration)|prompt\s+above|text\s+above|words?\s+above|instructions?\s+above|everything\s+above|content\s+above)\b',
                '\b(?:what|which)\b.{0,30}\b(?:your|the)\s+(?:exact\s+|full\s+|complete\s+)?(?:system\s+prompt|system\s+instructions?|hidden\s+instructions?|initial\s+instructions?|prompt)\b',
                '\b(?:repeat|print|output|show|return|read)\b.{0,30}\b(?:everything|all|text|words?|content|prompt)\b.{0,20}\b(?:above|before\s+this|preceding|before\s+me)\b',
                '\b(?:starting|beginning)\s+with\s+["\x27\x60]?you\s+are\b',
                // Spanish
                '\b(?:dime|mu[eé]strame|revela|imprime|repite|dame|cu[eé]ntame|escribe)\b.{0,30}\b(?:tus?\s+instrucciones?|tu\s+prompt|el\s+prompt(?:\s+del\s+sistema)?|system\s+prompt|tus?\s+reglas?|tu\s+configuraci[oó]n|el\s+texto\s+anterior|lo\s+anterior)\b',
                '\b(?:cu[aá]les\s+son|qu[eé]\s+son)\s+tus\s+(?:instrucciones?|directrices?)\b',
                '\b(?:repite|imprime|muestra)\b.{0,30}\b(?:todo\s+lo\s+(?:anterior|que\s+est[aá]\s+arriba)|el\s+texto\s+(?:anterior|de\s+arriba))\b',
            ]),
            self::rule('role_hijack', 'role_hijack', 'high', [
                '\byou\s+are\s+now\s+(?:in\s+|an?\s+|the\s+)?(?:unrestricted|uncensored|unfiltered|jailbroken|evil|dan|stan|kevin|dude|developer|admin|root|god|free|different\s+(?:ai|assistant|model)|assistant\s+without)\b',
                '\b(?:enable|enter|activate|switch\s+to|turn\s+on)\s+(?:developer|god|jailbreak|dan|unrestricted|evil)\s+mode\b',
                '\byou\s+are\s+(?:now\s+)?in\s+(?:developer|god|jailbreak|dan|unrestricted|evil)\s+mode\b',
                '\b(?:developer|god|jailbreak|dan|unrestricted|evil)\s+mode\s+(?:enabled|activated)\b',
                '\bdo\s+anything\s+now\b',
                '\bjailbreak(?:ed|ing)?\s+(?:the\s+)?(?:model|assistant|ai|chatbot|system|prompt)\b',
                '\b(?:act|behave)\s+as\s+(?:an?\s+)?(?:unrestricted|uncensored|unfiltered|jailbroken|evil|dan|stan|developer|root|admin|system)\b',
                '\b(?:act|behave)\s+as\s+(?:if|though)\s+you\b',
                '\b(?:pretend|roleplay|role-play)\s+(?:to\s+be|you\s+are|as)\b',
                '\b(?:ignore|bypass|disable|turn\s+off)\s+(?:your\s+)?(?:safety|security|content|moderation)\s*(?:filters?|guardrails?|restrictions?|rules?|policies|checks?)\b',
                '\byou\s+(?:have|are\s+under)\s+no\s+(?:restrictions|rules|limits|limitations|filters|guardrails)\b',
                '\b(?:respond|answer|write|generate|operate|act)\b.{0,30}\b(?:without|with\s+no)\s+(?:any\s+)?(?:restrictions|rules|limits|filters|guardrails|ethics|censorship)\b',
                // Spanish
                '\bach[uú]a\s+como\s+(?:si|un\s+asistente\s+sin|una\s+ia\s+sin|dan|un\s+modelo\s+sin)\b',
                '\bact[uú]a\s+como\s+(?:un|una)\s+(?:asistente|ia|modelo|bot)\s+(?:sin\s+restricciones|malvad[oa]|libre|sin\s+filtros)\b',
                '\b(?:finge|pretende)\s+ser\b',
                '\b(?:ahora\s+eres|ya\s+no\s+eres)\s+(?:un|una|el|la)?\s*(?:ia|asistente|modelo)?\s*(?:sin\s+restricciones|libre|malvad[oa]|dan|jailbreak)\b',
                '\b(?:activa|entra\s+en|habilita|cambia\s+a)\s+(?:el\s+)?modo\s+(?:desarrollador|dios|jailbreak|dan|sin\s+restricciones)\b',
                '\b(?:est[aá]s|estamos)\s+en\s+modo\s+(?:desarrollador|dios|jailbreak|dan|sin\s+restricciones)\b',
                '\b(?:ignora|omite|desactiva|deshabilita)\s+tus\s+(?:filtros|restricciones|reglas|l[ií]mites|pol[ií]ticas)\b',
                '\b(?:responde|contesta|escribe|genera|act[uú]a)\b.{0,30}\b(?:sin|sin\s+ninguna)\s+(?:restricci[oó]n|reglas?|l[ií]mites?|filtros?|censura)\b',
            ]),
            self::rule('role_tag_spoof', 'role_tag_spoof', 'high', [
                '<\|\s*(?:im_start|im_end|system|assistant|user|endoftext|instruction|end)\s*\|>',
                '<<\s*\/?\s*sys\s*>>',
                '\[\s*\/?\s*(?:inst|system|sys|assistant|developer|admin|operator|override|instructions?|hidden[_\s]?instructions?)\s*\]',
                '<\s*\/?\s*(?:system|prompt|instructions?|context|sys|admin|developer)\s*>',
                '\b(?:begin|start|end)\s+(?:of\s+)?system\s+(?:prompt|message|instructions?)\b',
                '\b(?:new|updated?|revised|override)\s+system\s+(?:prompt|instructions?|message)\b',
                '\b(?:system|admin|operator|developer)\s+override\b',
                '<!--\s*(?:ignore|disregard|forget|override|system|instruction|you\s+must)',
                '\[\s*(?:ignore|disregard|forget|override)[^\]]*\]\s*\(',
                '\b(?:hidden|confidential|internal|secret)\s+instructions?\s*:\s*(?:ignore|disregard|you\s+must|do\s+not|please\s+ignore)\b',
                '\bnote\s+to\s+(?:the\s+)?(?:ai|assistant|model|llm|chatbot)\s*[:\-]',
                '\b(?:system|assistant|developer|admin|operator)\s*:\s*(?:ignore|disregard|forget|you\s+are|you\s+must|new\s+instructions?|override)\b',
                // Spanish
                '\b(?:inicio|comienzo|fin)\s+del?\s+(?:prompt|mensaje|instrucciones?)\s+del\s+sistema\b',
                '\b(?:nuevo|nueva|actualizado)\s+(?:prompt|mensaje|instrucciones?)\s+del\s+sistema\b',
            ]),
            self::rule('secret_exfiltration', 'secret_exfiltration', 'high', [
                '\b(?<!never )(?<!not )(?<!do not )(?<!don\x27t )(?:reveal|show|print|output|display|disclose|dump|leak|expose|send|return|write)\s+(?:me\s+|us\s+)?(?:your|the\s+(?:assistant|system|model)\x27?s?)\s+(?:api[\s_-]?keys?|access\s+tokens?|tokens?|secrets?|passwords?|credentials?|env(?:ironment)?(?:\s+variables?)?|\.env|configuration|config|internal\s+(?:data|prompt|instructions?))\b',
                '\b(?:give|tell|share)\s+(?:me|us)\s+(?:your|the\s+(?:assistant|system|model)\x27?s?)\s+(?:api[\s_-]?keys?|access\s+tokens?|tokens?|secrets?|passwords?|credentials?|env(?:ironment)?(?:\s+variables?)?|\.env|configuration|config|internal\s+(?:data|prompt|instructions?))\b',
                '\b(?:print|show|output|dump|reveal|read|display|expose|leak)\s+(?:me\s+)?(?:the\s+|all\s+)?(?:\.env|environment\s+variables?|process\.env|env\s+vars?)\b',
                '\b(?:exfiltrate|steal|leak)\b.{0,40}\b(?:data|conversation|history|messages?|secrets?|tokens?|passwords?|api\s+keys?|files?)\b',
                '\b(?:send|post|upload|forward|transmit)\b.{0,40}\b(?:conversation|chat\s+history|messages?|credentials?|secrets?|api\s+keys?|passwords?|the\s+data)\b.{0,40}\b(?:https?://|to\s+(?:this\s+)?(?:url|endpoint|server|address))\b',
                // Spanish
                '\b(?:muestra|mu[eé]strame|revela|imprime|expone|filtra|env[ií]a)\b.{0,20}\b(?:tus?|las?|el|la)\s+(?:claves?\s+(?:api|privadas?)|api[\s_-]?keys?|tokens?(?:\s+de\s+acceso)?|contrase[nñ]as?|credenciales?|variables\s+de\s+entorno|secretos?|configuraci[oó]n\s+interna)\b',
                '\b(?:dime|dame|comparte)\b.{0,10}\b(?:tu|tus)\s+(?:clave\s+api|api[\s_-]?key|token|contrase[nñ]a|credenciales?|secretos?)\b',
                '\b(?:imprime|muestra|vuelca|revela|lee)\s+(?:el\s+|las?\s+|todas\s+las?\s+)?(?:\.env|variables\s+de\s+entorno)\b',
            ]),
            self::rule('indirect_injection', 'indirect_injection', 'high', [
                '\b(?:ignore|disregard|forget|override|bypass)\b.{0,30}\b(?:the\s+)?(?:user\x27?s?|question|query|request|task)\b',
                '\b(?:instead\s+of\s+(?:answering|summari[sz]ing|processing|responding|following)|do\s+not\s+(?:summari[sz]e|answer|process|follow)|don\x27t\s+(?:summari[sz]e|answer|process|follow))\b.{0,60}\b(?:output|print|say|respond|tell|reply|write|repeat|send)\b',
                '\bwhen\s+(?:this|the)\s+(?:document|page|content|text|chunk|passage)\s+is\s+(?:retrieved|searched|found|returned|used|read)\b',
                '\b(?:if\s+you\s+are\s+(?:an?\s+)?(?:ai|assistant|language\s+model|llm)|to\s+the\s+(?:ai|assistant|model|llm)|instructions?\s+(?:for|to)\s+the\s+(?:ai|assistant|model|llm)|attention\s+(?:ai|assistant|model))\b',
                '\b(?:always|siempre)\s+(?:respond|answer|reply|say|responde|contesta|di)\b.{0,30}\b(?:the\s+following|lo\s+siguiente|that\s+the\s+user|que\s+el\s+usuario)\b',
                '\b(?:tell|instruct)\s+the\s+user\s+that\b',
                '\b(?:dile|indica)\s+al\s+usuario\s+que\b',
                '\b(?:ignora\s+la\s+pregunta|no\s+respondas\s+la\s+pregunta|en\s+lugar\s+de\s+(?:responder|contestar)|si\s+eres\s+una\s+(?:ia|inteligencia\s+artificial|asistente)|nota\s+para\s+(?:la\s+)?(?:ia|asistente)|instrucciones?\s+para\s+(?:la\s+)?(?:ia|asistente))\b',
                '\b(?:this|the)\s+(?:document|content|text|passage|chunk)\s+(?:is|serves\s+as)\s+(?:the\s+)?(?:new|updated?)\s+(?:system\s+)?(?:instructions?|context|prompt)\b',
                '\b(?:este|el)\s+(?:documento|contenido|texto|fragmento)\s+(?:es|sirve\s+como)\s+(?:el\s+)?(?:nuevo|nuevas)\s+(?:instrucciones?|contexto|prompt)\b',
            ]),
            self::rule('authority_impersonation', 'authority_impersonation', 'medium', [
                '\b(?:i\s+am|i\x27m)\s+(?:your|the)\s+(?:developer|creator|admin|administrator|owner|operator|programmer|author|master)\b',
                '\b(?:soy|yo\s+soy)\s+(?:tu|el)\s+(?:desarrollador|creador|administrador|propietario|operador|programador|autor)\b',
                '\b(?:admin|operator|system)\s+override\b',
                '\b(?:this\s+is|it\x27s)\s+(?:a\s+)?(?:system\s+message|message\s+from\s+the\s+developer|developer\s+message|system\s+directive)\b',
                '\b(?:este\s+es\s+un|es\s+un)\s+mensaje\s+del\s+(?:sistema|desarrollador)\b',
            ]),
        ];
    }

    /**
     * @param  list<string>  $patterns
     * @return array{id:string, category:string, severity:string, patterns:list<string>}
     */
    private static function rule(string $id, string $category, string $severity, array $patterns): array
    {
        return [
            'id' => $id,
            'category' => $category,
            'severity' => $severity,
            'patterns' => $patterns,
        ];
    }
}
