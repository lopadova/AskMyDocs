# Card e form di AskMyDocs

Apri **Card e form** in UI Foundations all’indirizzo `/app/<teamHash>/developer/ui#cards-and-forms`. La sezione contiene un’impostazione di chat modificabile, una scheda di diagnostica, esempi di campi e i token applicati dal tema. Puoi provare salvataggio, validazione e ripristino su dati sintetici.

La pagina **Impostazioni runtime della piattaforma** applica queste composizioni ai form della chat, dei provider e della Knowledge Base. La guida operativa e la diagnostica usano il footer per le azioni di consultazione.

## Comporre una card

Usa `Card variant="settings"` con tre zone. Nell’header, la prima riga contiene `CardIcon`, `CardTitle` con un titolo semantico e l’eventuale `CardAction` al margine destro. `CardDescription` mette il sottotitolo su una riga separata a tutta larghezza. Un separatore precede `CardContent`. Se ci sono azioni conclusive, un secondo separatore precede `CardFooter`.

| Footer | Uso |
| --- | --- |
| `align="spread"` | I pulsanti si dividono tutta la riga in parti uguali. Su una card stretta vanno a capo mantenendo l’ordine. |
| `align="end"` | I pulsanti hanno la larghezza della loro etichetta e si raccolgono a destra, a sinistra nelle interfacce RTL. |

Per un provider raggruppa modello e chiave sotto lo stesso titolo. Se i due controlli si salvano separatamente, ognuno mantiene la propria azione. Se la modifica è atomica, un solo **Salva** chiude il form.

| Composizione | Corpo | Azioni |
| --- | --- | --- |
| Configurazione modificabile | Campi con valore effettivo e provenienza vicini al controllo | Una primaria per il salvataggio. Importazione e ripristino di livello quiet. |
| Provider | Modello e credenziale in gruppi distinti. Per la credenziale mostra stato e provenienza, con campo di sostituzione vuoto. | Salvataggio nel gruppo pertinente. Conferma per sovrascrittura o rimozione dell’override quando prevista dal flusso. |
| Diagnostica del deploy | Badge **Sola lettura** e lista descrittiva con parametro, valore e origine. Spiega come si cambia nel contesto operativo. | Collegamento alla guida quando serve. |

Metti le card in colonne solo quando ogni card può occupare almeno 320 px. Lascia che l’altezza segua il contenuto. A larghezze inferiori mantieni l’ordine di lettura in una colonna. Usa proprietà logiche per bordi e spaziature e isola con `bdi` identificativi e valori tecnici.

## Comporre un campo

`FormField` associa automaticamente l’etichetta, l’aiuto, lo stato e l’errore a un controllo. Usa `labelAction` per il comando di aiuto accanto all’etichetta e `status` per valore effettivo e provenienza. Passa tutte le proprietà ricevute al componente effettivo. Usa `Input` per testo, numeri e credenziali, `SelectField` per una scelta discreta e `Textarea` per testo su più righe.

```tsx
<FormField
    label={t('Default text model')}
    help={t('Enter a model identifier, for example openai/gpt-4o-mini.')}
    error={modelError}
    required
>
    {(control) => <Input {...control} dir="ltr" value={model}
        onChange={(event) => setModel(event.target.value)} />}
</FormField>
```

| Stato | Comportamento |
| --- | --- |
| Pronto | Mostra un’etichetta persistente. Usa l’aiuto per formato, unità o conseguenze. |
| Focus | Mantieni il contorno del controllo canonico e un ordine di tabulazione coerente con la lettura. |
| Errore | Mostra accanto al campo cosa correggere. Mantieni i valori inseriti e porta il focus al primo errore su invio. |
| Salvataggio | Usa `Button busy` e mantieni l’etichetta visibile. Impedisci il doppio invio. |
| Salvato | Aggiorna valore e origine dal risultato del salvataggio e annuncia l’esito vicino all’azione. |
| Disabilitato | Spiega la condizione che riabilita il controllo. |
| Sola lettura | Per la diagnostica usa una lista descrittiva. Usa `readOnly` quando mantenere un controllo selezionabile aiuta a copiare il valore. |

## Token e misure

| Elemento | Riferimento |
| --- | --- |
| Superficie della card | `--card` e `--card-foreground` |
| Bordo e raggio della card | `--panel-border-strong` e `--design-card-radius` |
| Inset e separatori della card | `--design-card-padding` con fallback a 24 px. Linee da 1 px con `--panel-border` tra le zone. |
| Bordo, raggio e focus del controllo | `--input`, `--design-control-radius`, `--ring` |
| Aiuto ed errore | `--fg-2` e `--err`, accompagnati da testo |
| Altezza e ritmo del form | Minimo 40 px per input e select, 44 px su touch o schermo stretto. 8 px dentro il campo, 16 px tra campi. |
| Azioni | `Button` canonico in taglia `md` nei form ordinari. Una primaria per gruppo. |

Il tema **Dynamic Office** riprende il navy e il lime del mockup. Le stesse composizioni ereditano i token delle altre identità e delle modalità chiara e scura.
