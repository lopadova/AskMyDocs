# Impostazioni runtime della piattaforma

Il pannello **Sistema → Impostazioni runtime della piattaforma** usa il permesso esistente `platform.admin`. L’API legge una allowlist di piattaforma e salva un solo override per richiesta. Gli override di organizzazione e progetto continuano a seguire le regole del catalogo `AppSettingRegistry`. Per `ai.provider`, l’organizzazione mantiene la precedenza sul valore globale.

La base dell’inventario è `develop` al commit `d8aa2c035eb78a5442b361294a4cea65327c56d4`. La generazione legge sorgenti versionati, i nomi in `.env.example` e i sorgenti dei package installati. La scansione dei pacchetti include il codice PHP e la configurazione dei package Padosoft installati, Laravel AI e Realtime Agent, oltre ai default di Laravel.

## Tranche runtime

Tutte le righe hanno scope globale. Il DB ha precedenza su ENV o default di configurazione. Il nuovo override è disponibile al prossimo ciclo Laravel di richiesta o job. Un processo che conserva lo scope oltre un ciclo rilegge l’archivio al primo accesso dopo la scadenza della cache interna di due secondi. I client AI ricreano l’istanza quando cambia la revisione delle impostazioni applicabili.

| Impostazione | Origine e default | Consumer ed effetto | Validazione e rischio |
| --- | --- | --- | --- |
| `ai.default` | `AI_PROVIDER`, `openai` | `AiManager`, fallback di `AppSettingsResolver` per `ai.provider`, widget, catalogo modelli, fallback OCR, metadati chat e bridge MCP. Imposta il provider di chat dove manca una scelta specifica. | Enum OpenAI, Anthropic, Gemini, OpenRouter, Regolo. Può cambiare compatibilità, costi e fornitore della richiesta. Il fallback del provider embedding rimane quello di deploy. |
| `ai.providers.openai.key` | `OPENAI_API_KEY`, assente | Client host e SDK OpenAI per inferenza standard, catalogo, controllo disponibilità OCR e benchmark. | Segreto cifrato, ASCII stampabile senza spazi, 1–4096 byte. Una chiave invalida interrompe i consumer interessati. Eval Harness e Realtime Agent conservano le proprie dipendenze ENV. |
| `ai.providers.anthropic.key` | `ANTHROPIC_API_KEY`, assente | Client host e SDK Anthropic per chat, catalogo e controlli locali di disponibilità. | Segreto cifrato con lo stesso limite. Una chiave invalida interrompe le chiamate Anthropic. |
| `ai.providers.gemini.key` | `GEMINI_API_KEY`, assente | Client host e SDK Gemini per chat, embedding e catalogo. | Segreto cifrato con lo stesso limite. Una chiave invalida può interrompere ingestione e retrieval se Gemini fornisce gli embedding. |
| `ai.providers.openrouter.key` | `OPENROUTER_API_KEY`, assente | Client host e SDK OpenRouter per chat, strumenti ed embedding. Usato anche da Jev, triage email, catalogo e contabilità QA. | Segreto cifrato con lo stesso limite. Una rotazione cambia l’autenticazione di più flussi. |
| `ai.providers.regolo.key` | `REGOLO_API_KEY`, assente | Client host e driver SDK Regolo per chat ed embedding, catalogo e controlli locali di disponibilità. | Segreto cifrato con lo stesso limite. Una chiave invalida può interrompere i consumer Regolo. |
| `ai.providers.openai.models.text.default` | `OPENAI_CHAT_MODEL`, `gpt-4o` | Adattatore OpenAI, fallback del modello testuale e dei flussi di visione che usano il modello predefinito. | Identificativo provider da 1–200 caratteri. Incide su costo, capacità e compatibilità di richieste senza un modello esplicito. |
| `ai.providers.anthropic.models.text.default` | `ANTHROPIC_CHAT_MODEL`, `claude-sonnet-4-20250514` | Adattatore Anthropic, modello testuale usato in assenza di una scelta esplicita. | Identificativo provider da 1–200 caratteri, stessi effetti sul traffico Anthropic. |
| `ai.providers.gemini.models.text.default` | `GEMINI_CHAT_MODEL`, `gemini-2.0-flash` | Adattatore Gemini, fallback testuale e visione dove viene selezionato il modello predefinito. | Identificativo provider da 1–200 caratteri, stessi effetti sul traffico Gemini. |
| `ai.providers.openrouter.models.text.default` | `OPENROUTER_CHAT_MODEL`, `openai/gpt-4o-mini` | Adattatore OpenRouter, fallback testuale per SDK e chiamate con strumenti. | Identificativo provider da 1–200 caratteri. I modelli disponibili differiscono per strumenti e parametri. |
| `ai.providers.regolo.models.text.default` | `REGOLO_CHAT_MODEL`, `Llama-3.3-70B-Instruct` | Adattatore Regolo per richieste testuali, modello di fallback. | Identificativo provider da 1–200 caratteri, stessi effetti sul traffico Regolo. |
| `ai.providers.openrouter.x_title` | `OPENROUTER_APP_NAME`, `AskMyDocs` | Campo di attribuzione di OpenRouter nei due trasporti, con header previsti da ciascun client. | Fino a 120 byte, senza caratteri di controllo. La stringa vuota è un override valido. |
| `kb.chunking.overlap_tokens` | `KB_CHUNK_OVERLAP_TOKENS`, `64` | `MarkdownChunker` duplica i paragrafi di coda nel segmento successivo entro il budget. Un ingest identico resta idempotente. | 0–256 token approssimati, zero disattiva la sovrapposizione. Il budget influisce sulla lunghezza dei nuovi segmenti e sul riuso degli embedding. |
| `kb.embedding_cache.enabled` | `KB_EMBEDDING_CACHE_ENABLED`, `true` | `EmbeddingCacheService` riusa vettori per testo, provider e modello. | Booleano, `false` è un override esplicito. Disattivarlo può aumentare le richieste al provider. |
| `kb.embedding_cache.retention_days` | `KB_EMBEDDING_CACHE_RETENTION_DAYS`, `30` | `PruneEmbeddingCacheCommand` applica la soglia alla data di ultimo uso, salvo opzione `--days`. | 1–3650 giorni. Una soglia più corta aumenta le espulsioni previste. Si applica dalla prossima esecuzione. |
| `kb.default_limit` | `KB_DEFAULT_LIMIT`, `8` | `ChatRetrievalService` ed `EvalRegistrar` passano il numero di risultati primari richiesti. | 1–100 segmenti. Limiti più alti possono aumentare latenza e contesto. I chiamanti con limiti espliciti mantengono le proprie scelte. |
| `kb.default_min_similarity` | `KB_MIN_SIMILARITY`, `0.30` | `ChatRetrievalService`, `BenchmarkRunner` ed `EvalRegistrar` passano il punteggio coseno minimo al recupero semantico. | Decimale finito da 0 a 1. Zero mantiene la soglia esplicita. Soglie più alte riducono i candidati semantici. |
| `kb.reranking.enabled` | `KB_RERANKING_ENABLED`, `true` | `KbSearchService` e `Reranker` abilitano l’ampliamento e il riordino dei candidati con più segnali. | Booleano. Incide su ranking, quantità di candidati e latenza. |
| `kb.prompt.timezone` | `KB_PROMPT_TIMEZONE`, `Europe/Rome` | `kb_rag.blade.php` presenta ora e data al modello nel fuso indicato. | Nome IANA. Il fuso influenza l’interpretazione temporale nelle risposte del prompt KB. |

Il pannello distingue override DB, ENV, default di configurazione, assenza e origine indeterminata. Quest’ultima si applica, per esempio, a una cache di config generata prima dell’aggiunta dei metadati. Per i segreti l’API emette solo stato, origine e la revisione casuale dell’override. La revisione serve a riconoscere una modifica concorrente, senza derivare alcun identificativo dal segreto. L’operazione `clear` elimina l’override e riapplica il fallback, anche quando il fallback è assente.

## Inventario e tranche successive

- `config.tsv` include dichiarazioni ENV e impostazioni con default fissi, riferimenti ai consumer e categorie già accertate. Una lettura statica del blocco padre indica una dipendenza da verificare.
- `env.tsv` raggruppa i riferimenti per chiave, inclusi bootstrap, comandi, toolchain, test, package e le dichiarazioni nell’esempio. Il conteggio comprende anche nomi come `PATH` e variabili di pipeline.
- `indiretti.tsv` traccia gli accessi dinamici e i file che richiedono un’ispezione manuale. Ad esempio, la selezione del provider tramite chiavi interpolate e i prefissi dei package si risolvono seguendo il consumer e la configurazione effettiva.

Per rigenerare l’inventario in `storage/app/runtime-settings-inventory`, eseguire `php scripts/inventory-runtime-settings.php` in un checkout con le dipendenze installate. I TSV sono evidenza statica. Effetto, unità, rischio, riavvio e scope sono verificati per le chiavi nella tabella della tranche. I candidati rimasti sono marcati da verificare o hanno il riferimento al catalogo preesistente. Nessuna chiave viene dichiarata inutilizzata dalla sola assenza di match.

| Perimetro residuo | Effetto già identificato | Trattamento |
| --- | --- | --- |
| `APP_KEY`, Passport, connessioni DB, cache, storage, code e Cloud disk | Bootstrap, decifratura, connessioni e ripristino Pact. `PactInstallationBackup` accede ancora al bootstrap ENV per il ripristino anticipato. | Bootstrap o deploy. Conservare i meccanismi di inizializzazione. |
| `AI_EMBEDDINGS_PROVIDER`, `KB_EMBEDDINGS_DIMENSIONS`, modelli embedding e dimensioni Regolo | Determinano spazio vettoriale, compatibilità colonne e cache. Modelli dello stesso numero di dimensioni possono comunque avere spazi distinti. | Tranche con ricalcolo verificato degli embedding e cambio coordinato dello schema. |
| URL dei provider, selezione di rete e trust, policy progetto, soglie di approvazione | Possono cambiare l’endpoint destinatario dei dati o indebolire un controllo. | Deploy fino alla verifica di policy e dipendenze. |
| Temperatura, timeout, token e versioni API | I cinque adattatori usano i valori predefiniti con precedenze per chiamata. I percorsi HTTP e SDK possono applicarli in modo diverso. | Confrontare i percorsi effettivi per provider e testare i domini ammessi prima dell’aggiunta. |
| `ai.chat_model`, `ai.chat_routing`, `ai.economy_max_price` | Default fissi di configurazione. `AgentChatModelScope` usa il modello per progetto/tenant e applica il prezzo all’instradamento OpenRouter quando è scelto il profilo economico. | Preservare precedenza esistente. `AppSettingRegistry` espone già modello e instradamento al rispettivo scope. |
| `OPENAI_API_KEY` in Realtime Agent ed Eval Harness | Il pacchetto voce legge `realtime-agent.providers.openai.api_key`. Eval Harness risolve i propri segreti di judge ed embedding, mentre `eval:nightly` ha ancora un controllo ENV indipendente. | Tranche trasporti package con prove dedicate e guardia per il traffico a pagamento. Tenere l’ENV per queste integrazioni. |
| `ASKMYDOCS_QA_*`, seed locali, password fixture e strumenti esterni | I valori di processo delimitano o alimentano runner QA, bootstrap e strumenti di sviluppo. Vari riferimenti sono costruiti dinamicamente. | Tenere il perimetro locale e dietro i gate esistenti. |
| `REGOLO_CHAT_MODEL_CHEAPEST`, `REGOLO_CHAT_MODEL_SMARTEST` | Il driver SDK dichiara gli accessor `cheapestTextModel()` e `smartestTextModel()`. Le chiamate AskMyDocs esaminate passano il modello predefinito o uno esplicito, senza usare i due profili. | Tracciare l’uso da parte di eventuali client SDK prima di dichiarare inutilizzate queste chiavi. |
| Multimodal Gateway | Nella base verificata non emerge un adapter con questo nome o un suo set di chiavi. Le integrazioni di visione trovate usano provider già presenti. | Identificare l’eventuale integrazione da una fonte di progetto prima di assegnarle campi. |

## Adozione e rollback

1. Eseguire la migrazione in un ambiente di verifica con valori sintetici e lasciare intatti gli ENV esistenti. Ricompilare la cache di configurazione del nuovo codice e ricaricare i processi già avviati con il codice precedente.
2. Verificare in web e queue worker origine, precedenze e revoca. Importare un valore per volta. Per sovrascrivere una riga, confermare con la revisione appena visualizzata. La stessa importazione ripetuta conserva una sola riga attiva e non aggiunge una seconda voce di audit.
3. Per tornare al fallback selezionare **Torna al valore di ambiente** o **Rimuovi l’override**. La scrittura e l’audit di attore, chiave, azione e orario sono nella stessa transazione. Il ripristino preserva le righe di audit.
4. Prima di pianificare una rimozione ENV, verificare gli usi condivisi nei package, predisporre la reversibilità sul gestore dei segreti e provare il cambio con `config:cache` e worker in esecuzione. Per una regressione del codice, ripristinare il rilascio precedente mantenendo config ed ENV disponibili. Eseguire il down della migrazione solo quando si è scelto di rimuovere anche override e audit.

## Revisione del pannello e diagnostica del deploy

La pagina `/app/system/runtime-settings` usa le schede **Chat predefinita**, **OpenAI**, **Anthropic**, **Google Gemini**, **OpenRouter**, **Regolo**, **Impostazioni della Knowledge Base** e **Gestite dal deploy**. Ciascun provider ha la propria scheda. La scheda Knowledge Base raggruppa ingestione, cache degli embedding e recupero. Le chiavi API mostrano stato e provenienza e usano un campo di sola scrittura. Le cinque integrazioni usano i nomi dei brand con la stessa icona locale della categoria, in assenza di asset approvati nel progetto.

L’indice della pagina porta direttamente al compito. Nella stessa scheda, il valore effettivo e la provenienza precedono il controllo, il salvataggio e le azioni secondarie. Le conferme ricevono il focus all’apertura. Le informazioni si possono aprire con mouse, tastiera o tocco. Su mobile i campi si impilano. Su schermi larghi i campi disponibili occupano la riga, con schede di altezza naturale. La pagina riusa i token dell’app, i pulsanti condivisi e le traduzioni IT/EN.

### Gestite dal deploy

`GET /api/system-admin/runtime-settings/deploy` è autorizzato da `platform.admin` e risponde con una proiezione fissa. Il pannello lo carica anche se la tabella degli override runtime manca. Il percorso di scrittura mantiene la propria allowlist delle 19 chiavi. Salvataggio, importazione e rimozione sono rifiutati per le chiavi diagnostiche e un’eventuale riga DB estranea alla allowlist viene ignorata.

| Voce diagnostica | Origine ed effetto verificati | Modifica operativa |
| --- | --- | --- |
| Provider embedding | Il selettore di `AiManager` distingue il provider esplicito, il default chat del deploy e il fallback automatico. Il fallback usa la disponibilità delle credenziali tramite la risoluzione AI già in uso. | Cambiare `AI_EMBEDDINGS_PROVIDER` nel deploy e coordinare il passaggio con il ricalcolo dei vettori. |
| Modello e dimensioni richieste | I getter usati da `PendingEmbeddingsGeneration` indicano il modello e le dimensioni della richiesta. Il gateway Regolo omette il parametro dimensioni, quindi il pannello indica che le determina il modello. Il provider di test riporta le dimensioni del suo vettore deterministico. | Verificare modello, parametri del driver e compatibilità della risposta prima di cambiare il deploy. |
| Dimensioni attese e larghezze installate | `KB_EMBEDDINGS_DIMENSIONS` è l’aspettativa operativa. Il catalogo PostgreSQL mostra separatamente le colonne pgvector di `knowledge_chunks` ed `embedding_cache`. Su SQLite la lettura delle larghezze di schema risulta non applicabile. | Coordinare configurazione, migrazioni vettoriali, ricalcolo dei segmenti, ricostruzione dell’indice e della cache. |
| Disco e prefisso delle fonti | `KbUploadStagingService` e `CanonicalWriter` usano `kb.sources.disk` e `kb.sources.path_prefix`. La vista mostra gli alias logici standard. Alias personalizzati e prefissi configurati sono rappresentati dal solo stato e dalla provenienza. I riferimenti già registrati e gli override di progetto possono usare altri dischi. | Migrare gli oggetti e verificare i riferimenti prima di modificare `KB_FILESYSTEM_DISK` o `KB_PATH_PREFIX`. |
| Dizionario full-text | `KbSearchService` usa `KB_FTS_LANGUAGE` come fallback. La migrazione di `idx_chunks_fts` lo usa nell’espressione GIN. Il pannello legge separatamente il dizionario dall’indice PostgreSQL valido, quando disponibile. | Aggiornare la configurazione e ricreare l’indice GIN con una migrazione coerente. |

I metadati di origine sono acquisiti durante il caricamento della configurazione e persistono con `config:cache`. Le origini indeterminate sono dichiarate tali. La proiezione espone soltanto scalari consentiti. Per lo storage evita dati del bucket, URL, credenziali e mappe per progetto. Le dimensioni richieste all’SDK descrivono il contratto della richiesta. L’output di un provider remoto richiede una verifica separata.

### Collaudo della revisione

- PHPUnit copre il permesso globale, i selettori arbitrari, le tre operazioni di scrittura rifiutate per ogni chiave diagnostica, l’assenza di aggiornamenti e audit e i valori sintetici esclusi dal payload. I test di regressione coprono gli override scrivibili, le credenziali e le precedenze tenant.
- Una singola istanza PostgreSQL temporanea ha verificato, con configurazione compilata e variabili sintetiche rimosse dal processo lettore, larghezze pgvector diverse nelle due colonne e un dizionario GIN diverso dalla configurazione corrente.
- Vitest e TypeScript verificano i componenti. Chromium apre la route autenticata del bundle di produzione tramite API sintetiche e traffico esterno bloccato. Il collaudo usa 1280 e 390 pixel, IT/EN, tema chiaro e scuro, RTL forzato e interazioni con tastiera, mouse e tocco. Gli screenshot locali sono in `storage/app/runtime-deployment-preview`.

## Guida operativa e assistente di pagina

In **Impostazioni runtime della piattaforma**, apri **Leggi la guida operativa** per seguire i passaggi su valore effettivo e provenienza, salvataggio, ripristino, rotazione delle chiavi, ricerca e deploy. **Chiedi all’assistente della pagina** apre la sidebar. Le domande suggerite compilano il campo. Premi **Invia la domanda** per avviare il turno. I collegamenti nelle risposte portano alle sezioni della guida.

L’assistente è disponibile anche in **Organizzazioni** e **Super amministratori**, per gli operatori con `platform.admin`. Cambiando pagina, la conversazione conserva la cronologia e usa il contesto della nuova pagina per la prossima domanda. **Nuova conversazione con l’assistente** consente di cancellare la cronologia con conferma.

Le istruzioni in italiano e inglese provengono da `resources/assistant/platform-guides.json`. La pagina usa lo stesso materiale che il server consegna all’assistente. Sono guide di consultazione, senza strumenti per leggere dati di clienti, campi compilati o credenziali, o per cambiare impostazioni. Il pacchetto salva i turni cifrati per operatore nel perimetro di piattaforma e ricontrolla l’autorizzazione durante il turno.

Il gateway richiede una risposta strutturata con testo e riferimenti alla guida aperta. Se il formato o i riferimenti non superano la validazione, la sidebar mostra il riepilogo della guida nella lingua dell’operatore e aggiunge i collegamenti verificati. Il riepilogo compare con l’intestazione **Dalla guida della pagina**. Viene salvato nello stesso turno, senza una seconda richiesta al provider.

### Installazione e limite della compatibilità

Composer blocca `padosoft/laravel-agent-sidebar` su 0.2.0 e installa il sorgente pubblicato. L’hook applicativo adatta i turni web senza strumenti all’SDK Laravel AI 0.11 già in uso in AskMyDocs e collega lo schema della risposta e il riepilogo alla validazione del pacchetto. La compatibilità copre questa guida di consultazione. Le funzioni opzionali del pacchetto, incluse memoria, MCP e PACT, richiedono un SDK e un’autorizzazione dedicati. Il provider usa il default runtime della piattaforma, con eventuale selezione specifica da configurazione della sidebar.

Le due migrazioni del pacchetto sono caricate dal service provider e fanno parte del normale `php artisan migrate`. Il collaudo di questo intervento usa database temporanei e provider simulati. I test PHP attraversano il gateway SDK con un trasporto simulato. Il collaudo Chromium apre la SPA compilata, segue le fonti della guida e verifica il cambio di pagina e il recupero della conversazione con API sintetiche.
