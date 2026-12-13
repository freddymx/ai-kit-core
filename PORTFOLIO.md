# ai-kit-core — motor RAG para Laravel

> Ficha de portafolio. Documentación de uso: [`README.md`](README.md) · Guía de desarrollo: [`DEVELOPMENT.md`](DEVELOPMENT.md)

## Qué es

El motor de la suite ai-kit: ingesta de documentos, troceado, embeddings, recuperación vectorial y agentes RAG sobre el **SDK oficial de Laravel AI** (`laravel/ai`).

Es un paquete *headless*: no depende de Filament, ni de Livewire, ni de un panel. Publica su lógica en cuatro superficies —interfaz, CLI, API HTTP y servidor MCP— y todas comparten la misma capa de servicios, de modo que el comportamiento RAG es idéntico se entre por donde se entre.

- **Paquete**: `freddymx/ai-kit-core` (MIT) en Packagist
- **Versión actual**: v0.6.0
- **Stack**: PHP 8.5+, Laravel 12 o 13, `laravel/ai ^1.4`, Pest 5
- **Commits**: 43 (22 jul – 12 dic 2026)

## El problema que resuelve

Montar un asistente RAG sobre documentos propios en Laravel exige cablear, como mínimo, doce piezas: parser de PDF/Word/Excel, troceado de texto, generación de embeddings, un almacén vectorial, búsqueda por similitud, orquestación de prompts, streaming, citas, historial de conversación y control de coste. Casi todas las bibliotecas resuelven **una** de esas piezas y te dejan a ti la integración y, sobre todo, la **base de datos vectorial**.

Este paquete asume la integración completa y **no exige infraestructura externa**:

- Driver `sqlite` por defecto: usa la extensión `sqlite-vec` si está disponible y, si no, cae a un **escaneo de coseno exacto en PHP puro**. Correcto en cualquier instalación, cero configuración.
- Driver `pgvector` para producción: columna `vector` con índices HNSW o IVFFlat y búsqueda por el operador `<=>`.

El resultado es la promesa del producto: `composer require` → `php artisan ai-kit:install` → un asistente *grounded* con citas sobre tus propios documentos, sin levantar nada más.

## Cómo funciona

```
createFromPath / createFromUrl
        │
        ▼
  ExtractText ──▶ ChunkDocument ──▶ EmbedChunks ──▶ índice vectorial
 (pdf/docx/xlsx/  (recursivo, con   (embeddings     (sqlite-vec
  html/md/txt)     conciencia de      del SDK)       o pgvector)
                   frases)
```

Tres decisiones estructurales:

1. **Contratos antes que implementaciones.** `TextExtractor`, `Chunker`, `Embedder`, `VectorIndex` y `Retriever` son interfaces; el service provider liga las implementaciones por defecto y cualquier alternativa se puede inyectar sin tocar el núcleo.
2. **Dos modos RAG tras un mismo contrato de recuperación.** `tool` (por defecto) da al agente una herramienta de búsqueda y deja que decida *cuándo* y *qué* buscar — RAG agentic, con soporte multi-salto. `inject` recupera el contexto y lo antepone al prompt — RAG clásico, más seguro con modelos pequeños porque el anclaje no depende de que el modelo elija buscar.
3. **La ingesta por lotes es encadenada y asíncrona por defecto.** `ExtractText → ChunkDocument → EmbedChunks` como *batch* con estado del documento `pending → processing → indexed` (o `failed`); el modo síncrono (`sync: true`) existe para el CLI y las demos, sin necesidad de worker.

## El resto de capacidades

- **Extractores sin dependencias donde se puede**: `.docx` y `.xlsx` se leen descomprimiendo el ZIP y parseando el XML, sin librerías adicionales; PDF usa `smalot/pdfparser`, cuyo mínimo se subió a propósito por los avisos de DoS de versiones anteriores.
- **Guarda SSRF** (`UrlGuard`) en la ingesta por URL: solo `http(s)`, rangos privados bloqueados, redirecciones revalidadas salto a salto y límite de bytes.
- **API HTTP autenticada** en `{prefix}/v1` (`ask`, `ask/stream`, `search`), con claves por token (`Authorization: Bearer` o `X-Api-Key`) **acotadas a colecciones y por tenant**. Solo se persiste el hash SHA-256; el token se muestra una única vez al crearlo o rotarlo.
- **Servidor MCP** con herramientas de búsqueda, pregunta, listado e ingesta, y **una skill por base de conocimiento** para que un agente externo pueda consultarla.
- **Multi-tenancy** en todas las tablas, con `BelongsToTenant` aplicando global scope y sellando `tenant_id` al crear. Sin tenant activo y tenancy activado, la configuración devuelve `null` en lugar de filtrar la fila ajena.
- **Configuración con la base de datos por encima del `.env`**: `AiProviderResolver` publica en cada request los valores efectivos en `config()` —también en `ai.providers.local`— de modo que la app gana sobre el archivo de entorno incluso si llama al SDK directamente. `config:cache` se salta ese paso a propósito: hornear valores de base de datos en la caché los dejaría obsoletos.
- **Coste y tokens**: `UsageStats` agrega totales, series diarias y coste estimado a partir del uso persistido por el SDK.
- **Borrado de conversaciones** seguro: el store del SDK no tiene método de borrado y su migración no cascada, así que se registra un observer `deleting` que limpia los mensajes en cualquier vía de borrado; los métodos `deleteForParticipant()` rechazan borrar conversaciones ajenas.

## Calidad

- **159 tests / 533 aserciones** (Pest 5 + Testbench), **verificados en verde el 13 de diciembre de 2026**.
- **Tests offline**: sin ninguna clave de API. El LLM se sustituye con dobles del SDK y los embeddings con un doble determinista (`FakeEmbedder`). CI puede correr sin secretos.
- Cobertura por área: ingesta, extracción, recuperación, agente y modos, API y API de claves, CLI, MCP y skills, estadísticas de uso, multi-tenancy, borrado de conversaciones, seguridad de ingesta por URL y el instalador.
- `composer validate` sin errores; flujo de upgrade documentado por versión en `UPGRADING.md`, con los interruptores de reversión.

## Detalles que cuentan en una entrevista

- **Cambiar de vendor sin romper a nadie.** El paquete pasó de `solution-forest/*` a `freddymx/*` en la versión 0.3 manteniendo el namespace `SolutionForest\AiKit\`. Ningún `use` de los usuarios se rompe; solo cambia el nombre en `composer.json`. Es un ejercicio de compatibilidad deliberada, no un descuido.
- **Una versión 0.3 rompía toda la suite a la vez.** La migración del SDK de Laravel AI 0.x a 1.x cambió cómo se persisten las conversaciones (`tool_calls` / `tool_results` → `steps`, `user_id` → `participant_type` / `participant_id`). Se documentó el backfill, se aceptaron ambas formas de leer el uso de tokens y se subió la versión mínima de los tres paquetes a la vez.
- **Desarrollo guiado por especificación.** El directorio `openspec/` guarda el ciclo `proposal → design → tasks → specs` para la función de acceso determinista a base de datos, con una especificación por capacidad.
- **Documentación en tres niveles**: `README.md` para consumo, `DEVELOPMENT.md` para mantenedores (objetivo, estado, estructura, clases clave) y `docs/api-keys.md` para integrar la API.

## Para el currículum

> **ai-kit-core** —motor RAG para Laravel sobre el SDK oficial de Laravel AI, publicado en Packagist (MIT)—: ingesta multi-formato (PDF, DOCX, XLSX, HTML, Markdown, CSV, URLs) con troceado consciente de frases, dos drivers vectoriales (SQLite sin infraestructura frente a pgvector), dos modos RAG (agentic con tool-calling y clásico por inyección), API HTTP con autenticación por claves acotadas por colección y tenant, servidor MCP con una skill por base de conocimiento, y configuración de proveedor resuelta desde base de datos por encima del `.env`. 159 tests offline sin claves de API.

## Límites honestos

- Es un motor de RAG, no un framework de agentes: no hay planificación, memoria a largo plazo ni evaluación automática de la calidad de la respuesta.
- El driver SQLite con escaneo de coseno en PHP puro es exacto pero no escala; es la opción para corpus pequeños y medianos, no para millones de fragmentos.
- El modo `tool` exige un modelo con tool-calling fiable; con modelos pequeños o locales hay que medirlo y, si falla, usar `inject`.
- Las citas son por documento, no por fragmento con anclaje en la página: la granularidad es "de qué documento salió esto".

## Ficha técnica

| | |
| --- | --- |
| Paquete | `freddymx/ai-kit-core` (MIT) |
| Versión | v0.6.0 |
| Requisitos | PHP 8.5+, Laravel 12 | 13, `laravel/ai ^1.4` |
| Tests | 159 tests / 533 aserciones |
| Commits | 43 |
| Volumen | ~10.600 líneas (src, tests, migraciones, config) |
| Superficies | Livewire UI · Artisan CLI · HTTP API · MCP server |
