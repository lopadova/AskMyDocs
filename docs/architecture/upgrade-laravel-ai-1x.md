# Specifiche di allineamento di AskMyDocs a laravel/ai 1.x e ai pacchetti Padosoft correnti

- **Stato:** proposta, solo specifica. Nessuna modifica a codice, `composer.json`, `composer.lock`, config o migrazioni è inclusa in questo documento.
- **Data della verifica:** 30 dicembre 2026.
- **Base analizzata:** `develop` @ `7cb6da8e373ff9f7d02589fba906a6b0e785ecb6` (ultimo commit 24 dicembre 2026, 11:00 ora di Roma). `develop` è il branch di integrazione secondo `docs/GITFLOW.md`.
- **Branch di default del repository:** `main` @ `3db1573eaabbec3f005e1ee71bc4bc4a728d3466` (ultimo commit 9 novembre 2026). `develop` è avanti di 217 commit e indietro di 0 rispetto a `main`.
- **Revisore suggerito:** `bramato` (Marco Bramato), autore di tutti gli ultimi 400 commit di `develop` (dal 26 ottobre al 24 dicembre 2026).
- **Riferimenti condivisi:** [standard architetturali](https://github.com/lopadova/agent-intel/tree/main/architecture) su `lopadova/agent-intel` (`architecture/standards.md`, `architecture/patterns.md`, `architecture/reusable-catalog.md`, `architecture/adr/`).

## 1. Stato attuale

### 1.1 Runtime

| Voce | Valore verificato |
|---|---|
| PHP | `composer.json`: `^8.3`, con `config.platform.php` = `8.3.0`. La CI (`.github/workflows/tests.yml`) esegue la suite principale su PHP **8.5**; alcuni job secondari usano ancora 8.3. |
| Laravel | `laravel/framework` v13.43.0 su `develop` (v13.37.0 su `main`) |
| Stack di riferimento | `padosoft/laravel-timbratore` `backend/composer.json`: `laravel/ai` `^1.6`, `laravel/mcp` `^1.2`, `laravel-flow` `^3.1`, `laravel-flow-ai` `^2.1`, `laravel-flow-connect` `^2.1`, `laravel-flow-admin` `^3.0`, `laravel-ai-finops` `^2.0.1`, `laravel-pii-redactor` `^2.0`, `laravel-agent-sidebar` `0.2.0` |

### 1.2 Come AskMyDocs chiama i modelli oggi

AskMyDocs non usa il loop agente di `laravel/ai` per la chat. Ha un proprio strato `App\Ai` (`AiManager`, `AiProviderInterface`, provider per OpenAI, Anthropic, Gemini, OpenRouter, Regolo) che delega in parte all'SDK:

- **Anthropic, Gemini, Regolo:** chat senza tool ed embeddings passano da `laravel/ai` tramite `SdkChat` / `RegoloProvider` e gli agenti anonimi `SdkAnonymousAgent` / `RegoloAnonymousAgent`.
- **OpenAI e OpenRouter sono ibridi.** La chat senza tool e gli embeddings passano dall'SDK. Il turno **con tool MCP** resta su `Http::` grezzo verso `/chat/completions` (`OpenAiProvider::chatViaHttpWithTools()`, righe 51-57; stessa logica in `OpenRouterProvider`). Anche Anthropic e Gemini hanno un ramo `Http::` grezzo per i turni con tool (`AnthropicProvider::chatWithHistory()`, righe 55-63; `GeminiProvider::chatWithHistory()`, righe 54-62). Il commento nel codice motiva la scelta così: l'SDK gestisce da sé il loop dei tool ed "non può ospitare" il loop esterno di AskMyDocs.
- `App\Ai\RuntimeSdkAiManager` estende `Laravel\Ai\AiManager` ed è registrato come singleton in `App\Providers\AiServiceProvider` (riga 14), per applicare gli override runtime delle impostazioni di piattaforma.
- Il metering FinOps delle chiamate SDK arriva dagli eventi `AgentPrompted` / `EmbeddingsGenerated`. Le chiamate residue su `Http::` sono registrate a mano da `App\FinOps\AiCallMeter`.
- I guardrail non sono montati come middleware agente: `App\Services\Guardrails\ChatGuardrails` è un adapter host che riproduce i controlli del pacchetto, perché la chat non passa dal loop agente dell'SDK.
- `app/Ai/Middleware/RetrieveKbContext.php` è marcato deprecato e non contiene logica: non è un middleware `laravel/ai`.

### 1.3 Differenze tra `main` e `develop` rilevanti per l'upgrade

| Pacchetto | `main` (lock) | `develop` (lock) |
|---|---|---|
| `laravel/mcp` | v0.9.6 (vincolo `^0.9`) | v1.2.1 (vincolo `^1.1`) |
| `padosoft/laravel-agent-sidebar` | assente | 0.2.0, fissato al commit `90a46e8` |
| `pact-protocol/laravel` | assente | v0.3.1 (richiede `laravel/mcp` `^1.1`) |

Su `develop` il passaggio di `laravel/mcp` da 0.x a 1.x è quindi già avvenuto in parte. Su `main` no.

## 2. Versioni di partenza e di arrivo

Versioni installate lette da `composer.lock` di `develop`; ultime stabili lette da tag e release GitHub (e da Packagist dove il repo non è accessibile).

| Pacchetto | Vincolo in `composer.json` | Installato (`develop`) | Arrivo proposto | Vincolo su `laravel/ai` della versione di arrivo | Motivo |
|---|---|---|---|---|---|
| `laravel/ai` | `^0.11` | v0.11.2 | **^1.7** (ultima stabile v1.7.0) | — | Major corrente. FinOps 2.0.1 richiede `^1.6`, Regolo 3.0 `^1.5`, sidebar `^1.4.1`. |
| `laravel/mcp` | `^1.1` (`main`: `^0.9`) | v1.2.1 (`main`: v0.9.6) | **^1.4** (v1.4.0) | — | `laravel/ai` 1.0 va in conflitto con `laravel/mcp` < 1.0. Guardrails 2.0 è testato con `laravel/mcp` `^1.4`. |
| `padosoft/laravel-ai-guardrails` | `^1.6` | v1.6.0 | **^2.0** (v2.0.0, 29 dicembre 2026) | `^1.0` | La 1.6.0 accetta solo `^0.8\|^0.9\|^0.10\|^0.11`: con `laravel/ai` 1.x Composer la rifiuta. La 1.x resta solo per chi è su 0.11. |
| `padosoft/laravel-ai-guardrails-admin` | `^1.0.0` | v1.1.0 | 1.1.0 (invariato) | non dipende da `laravel/ai` | Ultima stabile. |
| `padosoft/laravel-pii-redactor` | `^1.4` | v1.5.0 | **^2.0** (v2.0.0) | non dipende da `laravel/ai` | Allineamento allo stack (Timbratore `^2.0`). Guardrails 2.0 è testato con PII `^2.0`. |
| `padosoft/laravel-pii-redactor-admin` | `^1.0.2` | v1.1.0 | **bloccato** | — | La 1.1.0 richiede `laravel-pii-redactor` `^1.1 \|^1.2 \| dev-main`: Composer non la installa accanto alla 2.0 finché il vincolo non viene allargato a monte. |
| `padosoft/laravel-ai-finops` | `^1.4` | v1.7.0 | **^2.0.1** (v2.0.1) | `^1.6` (`conflict: <1.6`) | La 1.x leggerebbe le proprietà usage rinominate di `laravel/ai` 1.0 e fallirebbe dentro la chiamata AI. |
| `padosoft/laravel-ai-finops-admin` | `^1.2` | v1.5.1 | **bloccato** | — | La 1.5.1 richiede `laravel-ai-finops` `^1.7`: incompatibile con FinOps 2.0 finché non esce una release admin che allarga il vincolo. |
| `padosoft/laravel-ai-regolo` | `^2.0` | v2.0.0 | **^3.0** (v3.0.0) | `^1.5` | La 2.0.0 richiede `laravel/ai` `^0.11`. |
| `padosoft/eval-harness` | `^1.3.0` | **v1.6.0** | ^1.6 (v1.6.0) | non dipende da `laravel/ai` | Già installata l'ultima stabile. Conviene solo allineare il vincolo dichiarato a `^1.6`. |
| `padosoft/eval-harness-ui` (dev) | `^1.0` | v1.3.0 | 1.3.0 (invariato) | — | Ultima su Packagist. |
| `padosoft/laravel-flow` | `^2.5` | v2.6.0 | **^3.1** (v3.1.0). La **3.2.0** con la modalità incorporata è in arrivo, non ancora taggata | non dipende da `laravel/ai` | Stack di riferimento. Flow 3 richiede **PHP ^8.5**. |
| `padosoft/laravel-flow-admin` | `^2.4` | v2.4.0 | **^3.2** (v3.2.0) | — | La 3.x richiede `laravel-flow` `^3.0`. |
| `padosoft/laravel-flow-ai` | assente | assente | ^2.1 (v2.1.0), solo se serve | dev: `^1.0` | Non installato. Richiede PHP ^8.5 e Flow `^3.0`. |
| `padosoft/laravel-flow-connect` | assente | assente | ^2.1 (v2.1.0), solo se serve | — | Non installato. Richiede PHP ^8.5 e Flow `^3.0`. |
| `padosoft/laravel-ai-act-compliance` | `^1.5.0` | v1.9.0 | 1.9.0 (invariato) | `laravel/ai` solo in require-dev (`^0.11`) | Ultima stabile, nessun vincolo runtime su `laravel/ai`. |
| `padosoft/laravel-ai-act-compliance-admin` | `^1.5.0` | v1.8.0 | 1.8.0 (invariato) | — | Ultima stabile. |
| `padosoft/laravel-evidence-risk-review` | `^1.1` | v1.4.1 | 1.4.1 (invariato) | non dipende da `laravel/ai` | Ultima stabile. |
| `padosoft/laravel-evidence-risk-review-admin` | `^1.0` | v1.0.0 | 1.0.0 (invariato) | — | Ultima stabile. |
| `padosoft/laravel-routines` / `-contracts` | `^1.2` | v1.2.0 | 1.2.0 (invariato) | — | Ultima stabile. |
| `padosoft/askmydocs-mcp-pack` | `^2.0.1` | v2.0.1 | 2.0.1 (invariato) | non dipende da `laravel/ai` né da `laravel/mcp` | Ultima stabile. La convergenza su `laravel/mcp` ufficiale è una decisione separata (vedi 4.5). |
| `padosoft/laravel-agent-sidebar` | `0.2.0` (solo `develop`) | 0.2.0 al commit `90a46e8` | 0.2.0 dal tag, senza patch legacy | il sorgente richiede `^1.4.1` | Vedi 4.4. |
| `padosoft/askmydocs-connector-base` | `^1.6` | v1.6.0 | 1.6.0 | — | Ultima stabile. |
| `padosoft/askmydocs-connector-api` | `1.0.0-beta.5` | v1.0.0-beta.5 | beta.5 | — | Ultima disponibile; resta una patch Composer locale (vedi 4.5). |
| `askmydocs-connector-confluence`, `-evernote`, `-fabric`, `-google-drive`, `-jira`, `-notion`, `-onedrive` | `^1.2` | v1.2.0 | 1.2.0 | — | Ultime stabili. |
| `askmydocs-connector-freshdesk` | `^1.0` | v1.1.0 | 1.1.0 | — | Ultima stabile. |
| `askmydocs-connector-imap` | `^1.6.1` | v1.6.1 | 1.6.1 | — | Ultima stabile. |
| `askmydocs-connector-gmail` (repo `askmydocs-connector-gmail-api`) | `^1.0` | v1.0.0 | 1.0.0 | — | Ultima stabile. |
| `askmydocs-connector-microsoft-mail` (repo `askmydocs-connector-outlook-api`) | `^1.0` | v1.0.0 | 1.0.0 | — | Ultima stabile. |
| `askmydocs-connector-mcp` | `^1.0` | v1.0.0 | 1.0.0 | richiede `askmydocs-mcp-pack` `^2.0@dev` | Ultima stabile. |

I connettori non dichiarano dipendenze da `laravel/ai` o `laravel/mcp`: l'upgrade non li obbliga a cambiare versione. Vanno comunque rieseguiti i loro test dopo l'aggiornamento di `laravel/mcp`.

## 3. Breaking change e punti del codice da toccare

### 3.1 laravel/ai 0.11 → 1.x

Fonte: `UPGRADE.md` di `laravel/ai` v1.7.0, sezione "Upgrading To 1.0 From 0.11".

| Breaking change | Impatto su AskMyDocs | File / classi |
|---|---|---|
| `laravel/ai` 1.0 richiede `laravel/mcp` ≥ 1.0 | Già soddisfatto su `develop` (1.2.1). Da fare su `main` (0.9.6). | `composer.json` |
| `Usage::$promptTokens` / `$completionTokens` → `$inputTokens` / `$outputTokens`; i conteggi di cache e reasoning passano a `TextUsage` | **Rottura certa.** Accesso diretto alle proprietà rimosse. | `app/Ai/Providers/Concerns/SdkChat.php` righe 87, 251-252; `app/Ai/Providers/RegoloProvider.php` righe 288-289 |
| `EmbeddingsResponse::$tokens` → `$usage` | **Rottura certa.** | `app/Ai/Providers/Concerns/SdkChat.php` riga 245 (`$sdkResponse->tokens`); `app/Ai/Providers/RegoloProvider.php` riga 159 |
| Costruzione di `Laravel\Ai\Responses\Data\Usage` e di `EmbeddingsResponse` | **Rottura certa.** `AiCallMeter` costruisce `Usage` con argomenti nominati `promptTokens:` / `completionTokens:` e `EmbeddingsResponse` con `tokens:`. | `app/FinOps/AiCallMeter.php` righe 65-67 e 93-95 |
| Middleware agente: `handle(AgentPrompt, Closure)` → `handle(PendingStep, Closure)`, ritorno `StepResult` o `StepResponse`; il middleware viene invocato a ogni step di generazione | Nessun middleware agente proprio in `app/`. Impatta la **patch Composer della sidebar** (vedi 4.4) e i middleware di guardrails, che la 2.0 ha già adeguato. | `scripts/composer/patch-agent-sidebar-legacy-sdk.php` righe 8-22 |
| Streaming: uno `TextStart`/`TextEnd` per step; errori nello stream lanciano `StreamErrorException`; protocolli di stream come oggetti | Da verificare. `SdkChat` consuma `StreamStart`, `TextDelta`, `Error`, `StreamEnd` e legge `$stream->usage` (righe 77-87). | `app/Ai/Providers/Concerns/SdkChat.php`; `app/Agent/VerifiedSynthesisStream.php` |
| Eventi `AgentPrompted`, `AgentStreamed`, `AgentFailed` portano l'`AgentPrompt` originale | Impatta il metering FinOps nativo, risolto da FinOps 2.0. | listener di `laravel-ai-finops` |
| Conversazioni memorizzate: `tool_calls`/`tool_results` → `steps`, `approval_state` → `status` | Nessuna migrazione `agent_conversation_*` nel repository: AskMyDocs usa le proprie tabelle `conversations`. Da confermare che nessun codice legga le tabelle dell'SDK. | `database/migrations/` |
| Errori di credito/quota OpenAI lanciano `InsufficientCreditsException` invece di `RateLimitedException` (1.4) | Da verificare nei punti che catturano eccezioni del provider. | `app/Agent/AgentPostResearchResolution.php` riga 103 (cattura `Laravel\Ai\Exceptions\AiException`) |
| Gemini passa alla Interactions API; le opzioni provider grezze cambiano nome | Da verificare se AskMyDocs passa opzioni grezze a Gemini. | `app/Ai/Providers/GeminiProvider.php`, `SdkAnonymousAgent::providerOptions()` |
| `AnonymousAgent`, `HasProviderOptions`, `Lab`, `Files\Base64Image` | Da verificare la compatibilità delle firme. | `app/Ai/Providers/Internal/SdkAnonymousAgent.php`, `RegoloAnonymousAgent.php`, `app/Services/Kb/Ocr/Drivers/VisionLlmOcrDriver.php` |

I DTO interni di AskMyDocs (`App\Ai\AiResponse::$promptTokens`, `App\Ai\StreamChunk`, `App\FinOps\ChatTurnCostResolver`) non sono classi dell'SDK e non si rompono da soli. Vanno però rivisti se si vuole riportare i conteggi completi (cache, reasoning) introdotti dalla 1.0. Attenzione anche al formato JSON dello stream verso il frontend, che oggi usa le chiavi `promptTokens` / `completionTokens` (`app/Ai/StreamChunk.php` righe 22-29, 337-338): cambiarle sarebbe una rottura per i client.

### 3.2 laravel/mcp 0.x → 1.x

Fonte: `UPGRADE.md` di `laravel/mcp` v1.4.0. Su `develop` la versione installata è già 1.2.1, quindi questi punti vanno verificati come regressioni residue, non rifatti da zero. Su `main` sono ancora da affrontare.

- Protocollo di default `2026-07-28`; l'handshake `initialize` è sostituito da `server/discover` per i client moderni, ma i client `initialize` legacy continuano a funzionare. `app/Mcp/Client/McpHandshakeService.php` usa ancora `$client->initialize()` (riga 48) tramite il client di `askmydocs-mcp-pack`: da verificare contro server 1.x.
- Header HTTP `MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name` obbligatori sulle route `Mcp::web(...)` per i client moderni; un mismatch risponde 400 con codice `-32020`. Route coinvolte in `routes/ai.php`: `/mcp/kb` (`KnowledgeBaseServer`) e `/mcp/knowledge/{connection}` (`ConnectedProjectServer`).
- `Request::sessionId()` e l'header `MCP-Session-Id` rimossi; evento `SessionInitialized` rimosso.
- `resources/read` su URI non risolvibile risponde `-32602` invece di `-32002`. Coinvolti `app/Mcp/Methods/ReadCollectionResource.php` e `ListCollectionResources.php`.
- PKCE obbligatorio per `OAuthClient::redirect()`. Da verificare con `database/migrations/2026_10_21_000001_add_mcp_oauth_connections.php`.
- Superficie: 66 tool in `app/Mcp/Tools/`, `app/Mcp/Servers/*`, `app/Http/Middleware/EnforceMcpScope.php`, test `tests/Feature/Mcp/*` e `tests/Architecture/McpToolScopeMiddlewareCoverageTest.php`.

### 3.3 laravel-ai-guardrails 1.6 → 2.0

- Vincolo `laravel/ai` `^1.0`: va aggiornato solo dopo `laravel/ai`.
- Middleware di Control B / C sulla firma 1.x; i rifiuti sono `StepResponse` costruiti con `TextUsage`. AskMyDocs non monta questi middleware sulla chat, ma usa facade e contratti del pacchetto in `app/Services/Guardrails/ChatGuardrails.php` (`AiGuardrails`, `InjectionAuditStore`, `OutputStatStore`, `ControlMode`): verificare che queste API non siano cambiate.
- Control B controlla solo il primo step di generazione; Control C sanifica su `StepResult::then()`. Rilevante solo se in futuro i guardrail vengono montati come middleware agente.

### 3.4 laravel-pii-redactor 1.5 → 2.0

- Nessuna migrazione. Cambia il comportamento predefinito del pacchetto italiano: `address_it` richiede un numero civico (confidenza minima 0.5), `phone_it` riconosce più formati ma mai date, ore, importi e CAP.
- `RedactionStrategyFactory::names()` include `numbered`.
- Consumatori: `app/Pii/*` (observer di chat log, conversazioni, messaggi, audit), `app/Pii/AskMyDocsFlowPayloadRedactor.php`, `app/Http/Middleware/RedactChatPii.php`, `app/Providers/PiiBoundaryCoverageServiceProvider.php`, test `tests/Architecture/PiiRedactorIntegrationScopeTest.php` e `PiiRedactionMiddlewareScopeTest.php`.
- **Blocco:** `laravel-pii-redactor-admin` 1.1.0 non accetta la 2.0.

### 3.5 laravel-ai-finops 1.7 → 2.0.1

- Richiede `laravel/ai` `^1.6`.
- Due migrazioni nuove: `key_source` e indici compositi sul ledger; tabella `ai_finops_spend_counters`.
- I listini prezzi non si scaricano più dentro la richiesta: serve lo scheduler e `ai-finops:sync-prices` dopo il deploy; `pricing.cache_store` deve essere condiviso tra tenant. `POST pricing/sync` risponde 202 e non restituisce più `synced`.
- Cambi di comportamento: contatori di spesa budget, `user_id` sul ledger, conversione valuta OpenRouter (`credit_to_currency` default `null`), middleware del costo effettivo solo sugli host configurati.
- Costruttori cambiati per `MeteringListener`, `RunObserver`, `EnforcementListener`, `DatabaseUsageRecorder`. AskMyDocs risolve `MeteringListener` dal container in `app/FinOps/AiCallMeter.php` (righe 72, 99), ma va verificato che non lo costruisca con `new`.
- `AiCallEnvelope` ha un parametro finale `keySource`: `app/Realtime/ProjectRealtimeUsageToFinOps.php` costruisce questo envelope (righe 12, 63-94), quindi va ricontrollato.
- `OpenRouterPricingSource` del pacchetto estende ora `CachedFeedPricingSource`: verificare `app/FinOps/OpenRouterPricingSource.php`.
- **Blocco:** `laravel-ai-finops-admin` 1.5.1 richiede FinOps `^1.7`.

### 3.6 laravel-ai-regolo 2.0 → 3.0

- Richiede `laravel/ai` `^1.5`. Token di chat e trascrizione da `usage->inputTokens` / `usage->outputTokens`; embeddings da `usage->totalTokens()`.
- `app/Ai/Providers/RegoloProvider.php` legge `usage->promptTokens` / `completionTokens` e `$sdkResponse->tokens` per gli embeddings: da adeguare insieme a 3.1.

### 3.7 eval-harness 1.3 → 1.6

- Già installata la 1.6.0. Le release 1.4-1.6 aggiungono sito documentazione, campionamento ripetuto, baseline e gating di regressione per riga, conversione dei fallimenti in produzione in test di regressione. Nessun breaking change dichiarato.
- Consumatori: `app/Eval/EvalRegistrar.php`, `app/Eval/Metrics/*`, `app/Eval/Support/*`, `app/Providers/EvalHarnessUiIntegrationServiceProvider.php`.

### 3.8 laravel-flow 2.6 → 3.x e flow-admin 2.4 → 3.2

Fonte: `CHANGELOG.md` e `docs/UPGRADE.md` di `laravel-flow` v3.1.0.

- **PHP ^8.5 obbligatorio.** AskMyDocs dichiara `^8.3` e fissa la piattaforma a 8.3.0, anche se la CI principale gira già su 8.5.
- Nuovo stato `NodeState::TimedOut`: ogni `match` esaustivo su `NodeState` va aggiornato.
- `Contracts\DefinitionRepository::findById()` nuovo: riguarda solo repository custom.
- Job in coda `CoordinatorJob`, `NodeJob`, `ResumeTimerJob`: `handle()` cambia firma, vanno invocati solo tramite container.
- Timeout: un nodo oltre il tempo termina `timed_out` invece di `failed` / `dead_letter`. `flow:prune` elimina anche `partially_succeeded` e `dead_letter`.
- Migrazioni nuove: colonne v3 su `flow_runs`, `approvers` su `flow_approvals`, tabella `flow_run_daily_stats`.
- 3.1.0 è additiva: schema di input, dispatch idempotente, nodo `flow.respond`.
- **Superficie AskMyDocs:** 9 definizioni in `app/Flow/Definitions/`, circa 30 step in `app/Flow/Steps/`, 4 compensatori in `app/Flow/Compensators/`, `app/Flow/Admin/*`.
- **Decorator dello store:** `app/Flow/Persistence/TenantAwareFlowStore.php` implementa `FlowStore` e `RedactorAwareFlowStore`; `TenantAwareRunRepository` implementa `ConditionalRunRepository` e `RunRepository`; `TenantAwareRunNodeRepository` implementa `RunNodeRepository`. Anche `app/ApiTools/Flow/RuntimeFlowStore.php` implementa `RedactorAwareFlowStore`. Sono agganciati con `$this->app->extend(FlowStore::class, ...)` in `app/Providers/FlowServiceProvider.php` (righe 53-57). Ogni metodo aggiunto o cambiato nelle interfacce di Flow 3.x va riportato in questi decorator.
- `app/Actions/ActionApprovalService.php` usa `ApprovalTokenManager` e `FlowApprovalRecord` di Flow: è il meccanismo di approvazione delle azioni ed è sensibile ai cambi su `flow_approvals` (nuova colonna `approvers`, `ApproverResolver`).
- **Flow 3.2 (modalità incorporata):** non ancora rilasciata. Permetterà all'app ospite di salvare lo stato di Flow sulle proprie tabelle e nella propria transazione. Per AskMyDocs è rilevante per il decorator tenant, ma va rivalutata quando il tag esiste. Fino ad allora il target è 3.1.0.

## 4. Regole vincolanti dello stack aziendale

Riferimento: [architecture su lopadova/agent-intel](https://github.com/lopadova/agent-intel/tree/main/architecture), in particolare `standards.md` e l'ADR 0003 sul routing runtime senza fallback implicito.

### 4.1 `laravel/ai` è l'unico punto di chiamata ai modelli

Oggi non è rispettato: i turni con tool MCP passano da `Http::` grezzo in `OpenAiProvider`, `OpenRouterProvider`, `AnthropicProvider` e `GeminiProvider`. La specifica chiede di portare anche questi turni su `laravel/ai` (tool dichiarati all'SDK oppure `withTools()`, disponibile dalla 1.0), mantenendo il loop esterno di AskMyDocs sotto controllo dell'applicazione. Se un caso non è realizzabile con l'SDK, va documentato come eccezione motivata e approvata, non lasciato implicito. Il realtime (`agents-full-duplex/laravel-realtime-agent`) va censito a parte: verificare se chiama il provider fuori da `laravel/ai`.

### 4.2 Nessun fallback implicito tra provider (`no_implicit_fallback`)

- `laravel/ai` supporta il failover tra provider (`FailoverableException`, evento `AgentFailedOver`). Non va configurata una lista di provider di riserva che scatti da sola.
- `App\Ai\AiManager` sceglie automaticamente un provider di embeddings alternativo quando quello configurato non li supporta (`EMBEDDINGS_FALLBACK_ORDER`, righe 40, 154-170). È una selezione implicita di provider: va resa esplicita (errore chiaro o scelta configurata e registrata), anche perché cambiare provider di embeddings cambia la dimensione dei vettori.
- Un errore del provider deve fermare la richiesta e essere registrato, non essere ritentato in silenzio su un altro provider.

### 4.3 Gli agenti scrivono solo passando da bozza, anteprima, conferma e compensazione

- AskMyDocs ha già `app/Actions/ActionApprovalService.php` (approvazione di un `ActionIntent` con token monouso di Flow) e tool MCP "propose-only" verificati da `tests/Architecture/McpProposeOnlyToolsNoWriteTest.php`.
- L'upgrade non deve introdurre scritture dirette da parte di agenti o tool. Ogni azione con effetti passa da proposta/bozza, anteprima dell'impatto, conferma umana e compensazione (i compensatori Flow esistenti in `app/Flow/Compensators/`).
- Con Flow 3 gli approval gate possono essere legati agli approvatori (`ApproverResolver`): va deciso chi può approvare, senza indebolire il controllo attuale.

### 4.4 `laravel-agent-sidebar`

Su `develop` il pacchetto è dichiarato in `composer.json` `repositories` come pacchetto fissato al commit `90a46e8`, con il requisito riscritto a mano in `laravel/ai` `^0.11`. Lo stesso commit, letto dal tag `v0.2.0`, dichiara invece `laravel/ai` `^1.4.1`. In più `scripts/composer/patch-agent-sidebar-legacy-sdk.php` modifica il codice vendor dopo ogni installazione per adattarlo all'SDK 0.11 (middleware `AgentPrompt`, structured output). Dopo il passaggio a `laravel/ai` 1.x:
- togliere la riscrittura del requisito nella definizione `repositories`;
- rimuovere lo script `patch-agent-sidebar-legacy-sdk.php` dagli hook `post-install-cmd` / `post-update-cmd`;
- verificare la sidebar su `laravel/ai` 1.7 con i suoi test.

### 4.5 mcp pack e connettori

- `askmydocs-mcp-pack` 2.0.1 non dipende da `laravel/mcp`: ha un proprio client (`Padosoft\AskMyDocsMcpPack\Services\McpClient`) usato da `McpHandshakeService`. La convergenza su `laravel/mcp` ufficiale e `laravel-mcp-enterprise` è una decisione registrata negli standard condivisi, ma non è un prerequisito di questo upgrade. Qui si chiede solo di verificare che il client del pack funzioni con server e protocollo 1.x.
- `askmydocs-connector-api` è modificato da tre script Composer locali (`patch-api-connector-headers.php`, `patch-api-connector-structured-responses.php`, `patch-api-connector-identity-fields.php`): verificare che restino applicabili dopo l'aggiornamento delle dipendenze.

## 5. Ordine di aggiornamento

Ogni passo è una PR separata verso `develop`, con CI verde, secondo `docs/GITFLOW.md`.

0. **Prerequisiti.** Portare il vincolo PHP a `^8.5` e `config.platform.php` a 8.5 prima di Flow 3. Risolvere a monte i blocchi degli admin: `laravel-pii-redactor-admin` e `laravel-ai-finops-admin` devono accettare le major 2.0 dei rispettivi pacchetti. Finché non succede, PII 2.0 e FinOps 2.0 non sono installabili insieme ai loro admin.
1. **`laravel/ai` ^1.7 e `laravel/mcp` ^1.4** insieme. Adeguare usage, embeddings, streaming e sidebar (sezioni 3.1, 3.2, 4.4).
2. **`laravel-ai-guardrails` ^2.0.**
3. **`laravel-pii-redactor` ^2.0** (con admin compatibile).
4. **`laravel-ai-finops` ^2.0.1** (con admin compatibile), migrazioni e scheduler prezzi.
5. **`laravel-ai-regolo` ^3.0.**
6. **`eval-harness` 1.6**: già installato, allineare solo il vincolo.
7. **`laravel-flow` ^3.1 e `laravel-flow-admin` ^3.2**; `flow-ai` / `flow-connect` 2.1 solo se servono. Rivalutare la 3.2.0 quando è rilasciata.
8. **`askmydocs-mcp-pack` e connettori `askmydocs-connector-*`**: verifica di compatibilità, senza cambi di versione previsti.
9. **Regole di stack** (sezione 4): eliminazione dei percorsi `Http::` grezzi e del fallback implicito sugli embeddings. Può essere una PR dedicata dopo il passo 1.

## 6. Test e criteri di accettazione

- `composer why-not laravel/ai ^1.7` e `composer prohibits` non riportano conflitti; `composer.lock` mostra le versioni di arrivo della tabella.
- Suite completa verde su PHP 8.5, inclusi `tests/Architecture/*`.
- Nessun riferimento residuo a `->promptTokens`, `->completionTokens` o `EmbeddingsResponse->tokens` su oggetti di `Laravel\Ai` (ricerca nel codice dopo l'upgrade).
- Chat senza tool, chat con tool MCP, streaming, structured output, embeddings e OCR vision (`VisionLlmOcrDriver`) producono risposte e conteggi token coerenti con prima dell'upgrade, per tutti e cinque i provider.
- Il ledger FinOps registra ogni chiamata una sola volta (nessun doppio conteggio tra eventi SDK e `AiCallMeter`), con costi confrontabili prima e dopo.
- Endpoint MCP `/mcp/kb` e `/mcp/knowledge/{connection}`: handshake, `tools/list`, `tools/call`, risorse e scope invariati per i client supportati; test MCP aggiornati agli header richiesti da 1.x.
- Guardrails: audit delle injection e statistiche di output continuano ad alimentare il pannello admin in modalità enforce, monitor e off.
- PII: confronto prima/dopo su un campione di testi italiani con indirizzi e telefoni; decisione esplicita se mantenere il comportamento v1 (`address_it.min_confidence = 0`).
- Flow: le 9 definizioni girano, dry-run, approvazioni, compensazioni e isolamento tenant invariati; migrazioni v3 applicate; stati `timed_out` gestiti.
- Sidebar: funziona senza la patch legacy.
- Nessun fallback implicito: un test dimostra che, se il provider configurato fallisce o non supporta gli embeddings, la richiesta si ferma con un errore esplicito.
- Nessuna scrittura da agente senza approvazione: `McpProposeOnlyToolsNoWriteTest` e i test di `ActionApprovalService` restano verdi.

## 7. Rischi

| Rischio | Effetto | Mitigazione |
|---|---|---|
| Admin PII e FinOps non compatibili con le major 2.0 | Upgrade bloccato da Composer | Release a monte degli admin prima dei passi 3 e 4, oppure disattivazione temporanea degli admin solo se approvata |
| PHP minimo 8.5 per Flow 3 | Installazione impossibile con piattaforma 8.3 | Alzare vincolo e piattaforma; verificare ambienti di deploy |
| Conteggio token diverso nella 1.0 (cache e reasoning inclusi) | Costi FinOps e metriche cambiano a parità di traffico | Confronto dei costi su un periodo campione prima del rilascio |
| Percorsi `Http::` con tool | Restano fuori da `laravel/ai`, metering e guardrail uniformi | Piano dedicato (passo 9) |
| Decorator tenant di Flow | Rottura silenziosa se le interfacce cambiano | Confronto delle interfacce `FlowStore`, `RunRepository`, `RunNodeRepository` tra 2.6 e 3.x |
| Flow 3.2 non ancora rilasciata | Target che cambia durante il lavoro | Partire da 3.1.0, rivalutare la 3.2.0 alla pubblicazione |
| Client MCP legacy e header 1.x | Client che non inviano gli header ricevono 400 | Inventario dei client; test con client legacy e moderni |
| Patch Composer locali (sidebar, connector-api) | Patch che non si applicano o alterano codice nuovo | Rieseguire e verificare dopo ogni aggiornamento |
| Divergenza `main` / `develop` | Specifiche applicate al branch sbagliato | Lavorare su `develop`, dove `laravel/mcp` è già 1.2.1 |

## 8. Decisioni aperte per Lorenzo

1. Quando puntare a Flow 3.2.0 (modalità incorporata) invece che a 3.1.0, visto che la 3.2.0 non è ancora rilasciata.
2. Come trattare i due admin bloccati: attendere le release a monte oppure aggiornare gli admin.
3. Se il passaggio dei turni con tool da `Http::` a `laravel/ai` rientra in questo upgrade o in un intervento successivo.
