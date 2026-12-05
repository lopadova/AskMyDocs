# Risultati ordini durante la ricerca

## Perimetro e configurazione

Il percorso è riservato alla chat web testuale, con session evidence attiva. Riconosce una richiesta autonoma dello stato di 2–5 ordini espliciti, per esempio «Qual è lo stato degli ordini A-101, B-102 e C-103?» o «What is the status of orders A-101, B-102 and C-103?». Il formato è deliberatamente ristretto. I follow-up, le richieste composte e le sintassi fuori perimetro seguono il percorso ordinario.

`AGENT_PROGRESSIVE_ORDERS` è disattivata per impostazione predefinita. Il contratto iniziale abilita un tenant, un progetto e una rotta di dettaglio API. Esempio con valori fittizi:

```dotenv
AGENT_PROGRESSIVE_ORDERS=true
AGENT_PROGRESSIVE_ORDERS_CONTRACT='{"tenant":"order-fixture","project":"orders","route_id":42,"input":"id","identity":"order_code","status":"order_status","statuses":["Pending","Shipped"]}'
```

La rotta deve essere autorizzata dal catalogo della run e dalle fonti selezionate in chat. Deve essere di sola lettura, idempotente, non paginata e dichiarare il campo identità tra le proprie identity fields. Il contratto usa il parametro stringa richiesto dalla rotta. La ricerca KB usa il profilo e i filtri di progetto esistenti. Il percorso ordini emette una richiesta logica di dettaglio per ID e una ricerca KB condivisa. La KB usa prima i candidati esatti per tutti gli ID e, se serve, una sola ricerca semantica per contesto. Un punteggio di similarità non stabilisce l’identità di un ordine.

## Adozione e riproduzione

- `AgentLoop` riconosce le richieste ammesse e passa la raccolta a `AgentContextGenerator`. La wave usa la coda, lo slot di sessione e i limiti esistenti. Con due processi disponibili, parte il primo dettaglio API insieme alla ricerca KB e gli altri dettagli seguono nei batch successivi. La scadenza copre l’intera wave. Le richieste fisiche effettive comprendono gli eventuali retry del connettore. La quota per un risultato irrecuperabile è limitata al numero di tentativi consentiti.
- `AgentWaveExecutor` segnala la fine dei singoli processi, anche se un fratello avviato prima è ancora attivo. `AgentWaveCoordinator` adotta i risultati del percorso ordini nel callback. Il coordinatore mantiene la barriera ordinaria per interazioni, conferme di budget, decisioni successive e attese di `ToolContinuation` per i tool composti.
- Il coordinatore usa la riga della run per serializzare cancellazione e adozione. In una transazione salva esecuzione, conteggi, evidenza mascherata, `completed_actions` ed evento `research.orders`. L’esecuzione deve essere ancora `running`. I riferimenti ai risultati adottati sono nella sequenza degli eventi della run. Alla ripresa, le esecuzioni già adottate restano nel checkpoint. Quelle interrotte senza una continuazione non vengono ripetute alla cieca e ricevono il conteggio conservativo della quota già assegnata.
- Una scheda accetta lo stato corrente da un solo record API completo, con identità uguale all’ID inviato e valore ammesso dal contratto. Una email autorizzata può aggiungere una riga di fonte datata con una corrispondenza letterale come `Order A-101: Pending`. Una citazione priva di una singola riga attribuibile resta nella ricerca interna. Lo stato storico non aumenta il conteggio delle verifiche correnti. La scheda mostra le differenze tra fonti.
- Il log durevole contiene riferimenti alle esecuzioni. Il checkpoint conserva quali esecuzioni e impronte delle citazioni hanno superato la verifica. Il serializzatore riapplica l’ACL per SSE, polling e cronologia. Una rotta revocata, una email non più leggibile o una modifica della citazione fanno sparire la relativa prova alla rilettura. La verifica protegge le letture successive. Le fonti API sono attribuite a nome della rotta e ora dell’osservazione. Il dettaglio grezzo della chiamata resta fuori dai riferimenti chat di questo percorso.
- La chat aggiorna le schede per ID e presenta una sola conclusione persistita. La copertura finale enumera gli esiti verificati, mancanti, falliti o scaduti. La conclusione testuale è generata sul server senza un altro giro di planner o un modello per scheda. Gli eventi terminali chiudono la raccolta e pubblicano la copertura con le fonti ancora autorizzate.

## Collaudo e misurazione

La fixture web A/B/C usa un primo esito immediato, una ricerca email condivisa, B ritardato e C in errore con retry. Il test legge dal controller di polling durante la ricerca e poi riproduce gli stessi eventi via SSE e cronologia. Copre anche revoca di rotta e documento, accesso con altro utente e tenant, cancellazione e ripresa da una wave interrotta. Il test a processi nativi attende un segnale dal callback del processo veloce prima di lasciare terminare il fratello lento. Il test React verifica comparsa, aggiornamento della scheda e conclusione unica nel thread.

Con la stessa fixture e lo stesso input, il percorso progressivo ha effettuato quattro richieste API (un retry su C), una ricerca KB e zero richieste al modello. Il percorso ordinario ha effettuato quattro richieste API, una ricerca KB e quattro chiamate al modello fittizio (interpretazione, due decisioni del planner, sintesi). Il test con flag disattivata controlla il comportamento del percorso ordinario, usando una risposta di sintesi fittizia. Non è un confronto di accuratezza della sintesi. La fixture usa una risposta fittizia anche per il retrieval semantico e non misura la latenza del provider di embedding.

```sh
APP_CONFIG_CACHE=/private/tmp/askmydocs-order-tests-config.php \
  APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= APP_ENV=testing \
  ORDER_FIXTURE_TIMING=1 vendor/bin/phpunit tests/Feature/Agent/AgentProgressiveOrdersTest.php
```

Il comando imposta una chiave di test e un percorso cache isolato anche per i processi PHP. Nelle prove locali la prima risposta di polling con A è arrivata a 38–104 ms e il worker è terminato a 438–529 ms, tra sessione seriale e concorrente. Con la flag disattivata il worker è terminato a 445–478 ms, con una sola risposta alla fine. Questi tempi misurano il backend con database SQLite e trasporto HTTP finto.

Una prova separata in Chromium ha misurato 25,4 ms a 360 px in tema chiaro e 9,3 ms a 1060 px in tema scuro, dalla consegna dell’evento alla prima scheda con dimensione visibile nel layout. Ha verificato anche l’attivazione della citazione da tastiera. Questi campioni misurano il rendering isolato del componente, con le richieste di rete bloccate.

Per ripetere su staging, configurare un progetto con soli dati sintetici, una rotta fittizia con risposte e ritardi fissi e email con ID esatti, ambigui e divergenti. Eseguire la stessa richiesta con flag disattivata e attiva, tenendo fissi lunghezza dei ritardi, condizioni delle cache, carico, numero di worker, browser e trasporto. Registrare dal submit alla prima scheda effettivamente visibile e al finale, usando le mutazioni DOM nel browser e la sequenza dei frame SSE o delle risposte di polling. Confrontare i diagnostici `worker.execute` e la coda che lo precede, `orders.route` o `question.initial_plan`, `planner.decide`, `kb.exact_lookup` e gli span di embedding/retrieval, `tool.execute`, `orders.verify_observation` e `synthesis.execute`. Annotare i tentativi fisici, le inferenze, gli ID con esito corretto, gli ID mancanti e le citazioni verificabili. Misurare separatamente primo risultato e durata complessiva.

Per il rollback, disattivare la flag, ricaricare la configurazione e riavviare i worker delle due code. Le nuove richieste seguono il percorso ordinario. La cronologia conserva le schede già verificate finché il contratto corrisponde e le fonti restano autorizzate. La rimozione del contratto disattiva anche la proiezione delle schede storiche. Il percorso riutilizza lo schema del database esistente.
