# OpenElo – Design Document

> **Nota di missione (29 dicembre 2026).**
> OpenELO diventa la piattaforma dei **tornei asincroni a partecipazione
> dinamica**: un campionato svizzero aperto, asincrono e adattivo, con
> classifica a risultati selettivi (discussione del 23 dicembre 2026).
> Le missioni precedenti sono conservate integralmente:
> [Appendice C](#appendice-c--missione-inizio-dicembre-2026-tornei-un-turno-a-settimana)
> (tornei settimanali, svizzero e girone: ancora disponibili come sistemi),
> [Appendice B](#appendice-b--missione-agosto-2026-scuole-di-scacchi) (scuole)
> e [Appendice A](#appendice-a--missione-precedente-sistema-di-rating) (rating).

---

## 1. Visione (missione attuale)

> **Payoff: tornei di scacchi asincroni, aperti a tutti.**

Chiunque crea un account, crea un torneo, iscrive i giocatori e lancia i
turni; classifica e abbinamenti sono pubblici. Le partite si giocano offline,
online su una piattaforma indipendente da OpenELO, o in modo ibrido.

Il formato di riferimento è il **torneo asincrono a partecipazione dinamica**
(sistema `dynamic`, "Svizzero aperto asincrono"). Il principio: trasformare
il numero dispari di partecipanti da problema organizzativo a occasione di
gioco.

---

## 2. Regole del formato dinamico

### 2.1 Struttura

* **turni mensili** (giorni per turno = 30, modificabile): i giocatori
  concordano data e ora entro il mese
* **nessun numero di turni prefissato**: l'organizzatore conclude il torneo
  quando vuole
* **iscrizioni sempre aperte**: chi si iscrive gioca dal **turno successivo**
* **indisponibilità**: un giocatore può saltare un turno senza abbandonare il
  torneo, conservando tutti i risultati (`tournament_absences`)

### 2.2 Abbinamenti

* i giocatori disponibili sono ordinati come in classifica (migliori N
  risultati); chi non ha ancora giocato si colloca per elo
* si abbinano i **vicini**: 1°–2°, 3°–4°, … evitando le partite già giocate
  (backtracking; ripetizioni solo se inevitabili, e comunque minimizzate)
* **niente bye: il triangolo**. Con un numero dispari gli ultimi tre formano un
  triangolo e il **penultimo gioca due partite**. Con 11 giocatori:
  1–2, 3–4, 5–6, 7–8, **9–10, 10–11**. Entrambe le partite sono ufficiali.
  Se il triangolo in fondo creerebbe una ripetizione, si risale la classifica
  o gioca due volte un altro dei tre
* colori: bilanciamento e alternanza come nello svizzero; chi gioca due
  partite ha un bianco e un nero

### 2.3 Classifica a risultati selettivi

* la classifica somma i **migliori N risultati** (`counted_results`,
  default 4): vittoria 1, patta ½, sconfitta 0, massimo N punti
* chi gioca di più non può superare il massimo degli altri, ma ha più
  occasioni: il doppio turno del penultimo è una **funzione di recupero**
* **quali partite compongono il BEST**: i punteggi più alti; a parità di
  punteggio (es. più vittorie di quante ne contino) si scelgono le partite
  contro gli avversari con il BEST più alto, poi con più punti totali, poi la
  più vecchia. Vale anche per patte e sconfitte
* **spareggi**, calcolati sulle stesse N partite:
  1. **Buchholz**: somma dei BEST degli avversari di quelle partite
  2. **progressive score**: progressivo dei punti di quelle partite in ordine
     di turno, sommato (es. 1, 1, ½, 1 → 1 + 2 + 2½ + 3½ = 9)
* tutto è **descrivibile**: nella pagella del giocatore (clic sul nome in
  classifica) si vedono le partite contate (★) e il calcolo di BEST, Buchholz
  e progressive
* (spareggi provvisori, superati: media punti per partita, poi vittorie)

### 2.4 Riorganizzazione di un turno avviato

**Doppio turno una sola volta**: nel torneo un giocatore può fare il doppio
turno (il triangolo) una volta sola. Vale al lancio del turno e in Rigenera
turno; solo quando tutti l'hanno già avuto si torna a riassegnarlo.

**Rigenera turno** (Gestione turni, accanto ad Annulla turno, con conferma):
ricostruisce il turno aperto con i presenti/assenti attuali cambiando il meno
possibile. Restano le partite con risultato e quelle senza risultato i cui
giocatori sono ancora presenti; se serve disfarne qualcuna si parte dal basso,
così si preservano gli abbinamenti in alto (punteggi migliori). I giocatori
rimasti senza partita si abbinano tra loro (vicini in classifica, triangolo se
dispari, oppure uno si aggiunge a chi gioca già, dal basso). Le rivincite solo
se non c'è alternativa, il meno possibile, con i colori invertiti rispetto alla
loro partita precedente. I **nuovi iscritti** entrano nel turno rigenerato
come chi comunica la presenza all'ultimo minuto (senza rigenerare, giocano
dal turno successivo).


Durante il mese l'organizzatore può **riabbinare** il turno in corso: le
partite con un risultato restano, le altre vengono rifatte escludendo i
giocatori indicati come indisponibili. Chi si è iscritto dopo il lancio non
entra (`tournament_rounds.max_player_id`).

### 2.5 Filosofia

* nessun bye e nessun punto assegnato senza giocare
* nessun obbligo di partecipazione continuativa
* iscrizioni dinamiche
* possibilità di recuperare risultati negativi
* conta la qualità dei risultati più della quantità

### 2.6 Da precisare

* criteri di spareggio definitivi
* regole di dettaglio sui colori
* eventuale numero massimo di turni / durata della stagione
* i forfait oggi contano come risultati (vittoria a tavolino = 1)

---

## 3. Ruoli sul torneo

* **Creatore** (`tournaments.organizer_id`): può tutto.
* **Amministratori** (`tournament_admins`): invitati dal creatore via email;
  accettano con un account registrato con **quello stesso indirizzo** (dal
  link dell'email o dalla dashboard). Possono gestire tutti i dati del torneo:
  giocatori, disponibilità, turni (lanciare, annullare, riorganizzare),
  risultati, impostazioni, conclusione/riapertura.
  **Non possono** eliminare il torneo né nominare o rimuovere amministratori.
* Il creatore può annullare un invito o rimuovere un amministratore in
  qualsiasi momento (`status = revoked`, nulla viene cancellato).

I risultati li inseriscono creatore e amministratori; i giocatori no (per ora).

### Archivio

Eliminare un torneo lo sposta **in archivio** (`archived_at`): sparisce dalle
liste e dalla pagina pubblica, gli amministratori non lo vedono più. Dall'archivio
il creatore può **ripristinarlo** o **eliminarlo di nuovo** (`deleted_at`).
Entrambi i passi sono soft delete: nel database non si cancella nulla.

---

---

# Appendice C — Missione inizio dicembre 2026 (tornei, un turno a settimana)

> Conservata per riferimento. Svizzero e girone all'italiana restano
> disponibili come sistemi alternativi al formato dinamico.

## 1. Visione

> **Payoff: tornei di scacchi, un turno a settimana.**

Chiunque crea un account e può:

* creare **tornei**
* **iscrivere i giocatori**
* **lanciare i turni**
* tenere **pubblici classifica e abbinamenti**

Le partite si giocano **offline** (alla scacchiera), **online su una
piattaforma indipendente da OpenELO** (Lichess, Chess.com, ...) oppure in modo
**ibrido**. OpenELO non ospita le partite: conduce il torneo.

L'idea principale è il **torneo asincrono, un turno per settimana**: ogni turno
ha una scadenza, i giocatori si accordano su quando giocare, l'organizzatore
registra i risultati e lancia il turno successivo.

---

## 2. Utente principale

L'**organizzatore** (direttore di torneo): circolo, istruttore, gruppo di
amici, community online. Ha un account vero (la tabella `instructors` è
riusata come account generico) e gestisce solo i propri tornei.

Il **giocatore** e il **pubblico** non hanno bisogno di account: consultano la
pagina pubblica del torneo.

---

## 3. Concetti fondamentali

### 3.1 Torneo (`tournaments`)

Nome, descrizione/regolamento, sede, modalità (`offline` / `online` /
`hybrid`), piattaforma online, sistema (`swiss` / `round_robin`), turni
previsti (solo svizzero), giorni per turno (default 7), cadenza, data di
inizio, visibilità pubblica.
Stato: `registration` → `running` → `finished` (riapribile).

### 3.2 Giocatore (`tournament_players`)

Iscritto a **un** torneo: nome, cognome, elo, circolo, nickname online, email.
Il numero di tabellone (`seed`) viene congelato al lancio del primo turno
(elo decrescente, poi ordine di iscrizione). Un giocatore che ha già giocato
non si cancella: si **ritira** (`status = withdrawn`) e non viene più abbinato.
`student_id` è il ponte opzionale verso gli studenti dell'area scuola.

### 3.3 Turno (`tournament_rounds`)

Numero, data di lancio, **scadenza** (lancio + giorni per turno), stato
`open` / `closed`. Un turno si lancia solo quando il precedente ha tutti i
risultati; l'ultimo turno si può annullare finché non ha risultati.

### 3.4 Abbinamento (`tournament_pairings`)

Scacchiera, bianco, nero (`NULL` = riposo), risultato (`1-0`, `0-1`,
`1/2-1/2`, `+-`, `-+`, `0-0`, `bye`), link alla partita online.

**Chi inserisce i risultati:** per ora **solo il creatore del torneo**.
L'inserimento da parte dei giocatori resta un'ipotesi futura (roadmap).

---

## 4. Abbinamenti

* **Svizzero** (variante olandese semplificata): gruppi di punteggio, metà
  alta contro metà bassa, nessuna partita ripetuta (backtracking; solo se
  impossibile si ammettono ripetizioni), bilanciamento colori, riposo al
  giocatore con meno punti che non l'ha ancora avuto (vale 1 punto).
  **Non è certificato FIDE.**
* **Girone all'italiana**: tabelle di Berger (metodo del cerchio), generate
  turno per turno a partire dai numeri di tabellone; le partite contro un
  ritirato diventano forfait automatici.

### Spareggi

* svizzero: Buchholz Cut 1, Buchholz, Sonneborn-Berger, vittorie
* girone: Sonneborn-Berger, vittorie
* dinamico: Buchholz e progressive score sulle partite del BEST (vedi §2.3)

### Motori di abbinamento esterni (roadmap)

**JaVaFo** (Roberto Ricca, sistema olandese FIDE C.04.3, approvato FIDE, Java,
input/output in formato TRF) e **bbpPairings** (open source, C++, approvato
FIDE) sono i riferimenti per un abbinamento certificato. Ipotesi: esportazione
TRF del torneo + motore esterno opzionale dove l'hosting permette di eseguirlo,
con il motore interno come ripiego. Da verificare la licenza di JaVaFo prima di
distribuirlo.

---

## 5. Rapporto con le missioni precedenti

* **Scuola (ago 2026)**: pagine, tabelle e codice intatti, raggiungibili via
  URL (`?page=home_school`, `?page=dashboard_school`, `?page=classes`, ...).
  Una classe si può importare come elenco giocatori di un torneo.
* **Rating (originale)**: intatto, raggiungibile via URL
  (`?page=home_rating`, `?page=circuits`, ...). Ipotesi di riuso: i risultati
  dei tornei alimentano il rating Elo di un circuito.

---

## 6. Lingua

Invariato: multilingua completo, lancio **solo in italiano** (`FORCE_LANG=it`).

---

## 7. Roadmap

* esportazione TRF e motore esterno (JaVaFo / bbpPairings)
* inserimento risultati da parte dei giocatori, con conferma dell'avversario
* notifiche email del turno (abbinamento, scadenza, promemoria)
* iscrizione online dei giocatori dalla pagina pubblica
* altri sistemi: eliminazione diretta, ladder (vedi idee nel TODO)
* aggancio al rating Elo di circuito (motore legacy)

---

---

# Appendice B — Missione agosto 2026 (scuole di scacchi)

> Conservata per riferimento: il codice corrispondente è ancora nel repository
> e funzionante.

## 1. Visione

> **Payoff: gestisci facilmente corsi di scacchi e laboratori scolastici.**

**OpenElo** è una piattaforma per **istruttori di scacchi** che tengono corsi
al circolo e laboratori nelle scuole.

Il filo conduttore è uno solo: **semplicità**.

* l'istruttore si registra da solo, in autonomia (email + password)
* crea i propri **corsi e laboratori** (le "classi")
* carica i propri **ragazzi** e li iscrive alle classi
* segue il percorso e i progressi di ognuno

Il secondo pilastro è **il passaggio agevole verso il circuito FSI**: le
anagrafiche sono complete e ordinate, così portare i ragazzi ai **Giochi
Giovanili**, ai **campionati provinciali** e ai **tornei scolastici** non
significa rifare gli elenchi ogni volta.

OpenElo non sostituisce la FSI e non ne è un servizio ufficiale: tiene in
ordine i dati dell'istruttore perché quel passaggio costi minuti e non serate.

Il principio chiave è:

> **l'istruttore è il proprietario dei suoi dati: i suoi corsi, i suoi ragazzi.**

---

## 2. Utente principale

L'**istruttore indipendente**:

* insegna scacchi per conto proprio o dentro una scuola/accademia
* ha un account vero (registrazione con email e password)
* vede **solo** le proprie classi e i propri studenti (isolamento totale per istruttore)
* può indicare il nome della sua scuola/accademia nel profilo

In futuro: scuole con più istruttori, ruoli, genitori con accesso in lettura.

---

## 3. Concetti fondamentali 

### 3.1 Istruttore (`instructors`)

Account della piattaforma. Registrazione libera, conferma email (non bloccante:
l'account è già usabile, il link serve a verificare l'indirizzo), reset password.

### 3.2 Classe (`classes`)

Un corso tenuto da un istruttore: nome, livello, sede, orario, date di inizio/fine,
numero massimo di studenti, stato (`active` / `archived`).

### 3.3 Studente (`students`)

Una persona seguita dall'istruttore: anagrafica, contatti, contatti del genitore
per i minorenni, livello, rating, note.
Uno studente appartiene a **un** istruttore e può frequentare **più classi**.

### 3.4 Iscrizione (`class_students`)

Il legame studente ↔ classe. Le rimozioni sono "soft" (`status = 'left'`):
lo storico delle iscrizioni non viene mai perso.

---

## 4. Modello dati 

```
instructors ──< classes ──< class_students >── students >── instructors
     │                                                          │
     └──< instructor_tokens (verifica email, reset password)     │
                                                                 │
students.player_id ─ ─ ─ (ponte opzionale verso il modello legacy `players`)
```

Ogni query dell'area scuola è filtrata per `instructor_id`: un istruttore non
può in nessun caso vedere o modificare i dati di un altro.

---

## 5. Rapporto con il sistema di rating legacy

Il sistema di rating (circuiti, circoli, giocatori, partite, Elo) **non è stato
rimosso**: codice, tabelle e pagine sono intatti e ancora raggiungibili via URL
(`?page=circuits`, `?page=home_rating`, ecc.), semplicemente non sono più
collegati nella navigazione principale.

L'ipotesi di riuso è precisa:

| Legacy            | Scuola                                           |
|-------------------|--------------------------------------------------|
| circuito          | rete di scuole che si riconoscono a vicenda      |
| società / circolo | la scuola dell'istruttore                        |
| giocatore         | studente promosso a giocatore con rating         |
| partita validata  | partita interna al corso / torneo di classe      |

Il campo `students.player_id` è già predisposto come ponte fra i due mondi.

---

## 6. Lingua

Il multilingua (IT/EN) resta una feature completa: tutte le traduzioni inglesi
sono mantenute. Per il lancio però la lingua è **forzata a italiano** via
`FORCE_LANG` (`src/config.php`), e il selettore di lingua è nascosto.
Per riattivare il multilingua basta impostare `FORCE_LANG=''`.

---

## 7. Roadmap (da definire progressivamente)

Prossime funzioni candidate, in ordine di utilità per l'istruttore:

* lezioni e calendario del corso
* registro presenze
* pagamenti / quote di iscrizione
* materiale didattico ed esercizi assegnati
* progressi e valutazioni per studente
* comunicazioni ai genitori
* tornei interni alla scuola (aggancio al motore Elo legacy)

---

---

# Appendice A — Missione precedente (sistema di rating)

> Tutto quanto segue descrive la missione originale del progetto.
> È conservato per riferimento: il codice corrispondente è ancora nel repository
> e funzionante.

## 1. Visione

**OpenElo** è un sistema open-source di rating scacchistico basato su Elo, pensato per tornei e partite **fuori dal circuito FIDE**, con l’obiettivo di:

* ridurre drasticamente i costi organizzativi
* mantenere credibilità statistica
* evitare un’autorità centrale
* fondarsi su **fiducia locale (circuiti)** e **validazione via email**

Il principio chiave è:

> **il rating non è globale: vale solo all’interno di un circuito di fiducia**.

---

## 2. Concetti fondamentali

### 2.1 Circuito

Un **circuito** è un perimetro di fiducia creato dagli utenti.

* rappresenta una comunità (es. più circoli che collaborano)
* definisce dove il rating è valido
* funge da equivalente leggero di una federazione

Il trust non è nei singoli, ma nel **circuito**.

---

### 2.2 Società (Circolo)

Una **società**:

* è creata da un presidente (email)
* aderisce a uno o più circuiti
* fornisce un validatore umano (il presidente)

---

### 2.3 Giocatore

Un **giocatore**:

* è una persona fisica
* viene creato con nome, cognome ed email
* può appartenere a più circuiti
* ha **un rating distinto per ogni circuito**

---

### 2.4 Rating

* Il rating è basato su **Elo classico**
* Non esiste un rating globale
* Ogni coppia (giocatore, circuito) ha il proprio Elo

Questo riflette il fatto che Elo misura **relazioni locali**, non abilità assoluta.

---

## 3. Principio di fiducia

OpenElo evita il problema del consenso ingenuo introducendo:

* identità persistenti (email)
* validazione da terza parte (presidente di società)
* perimetri di fiducia (circuiti)

Una partita è valida **solo se certificata**.

---

## 4. Workflow basato su email

Tutto il sistema è progettato come **email-first**, senza login complessi.

### 4.1 Creazione circuito

1. Utente inserisce nome circuito + email
2. Email di conferma
3. Circuito attivo

---

### 4.2 Creazione giocatore

1. Inserimento nome, cognome, email
2. Email di conferma
3. Giocatore attivo

---

### 4.3 Creazione società

1. Inserimento nome società + email presidente
2. Email di conferma al presidente
3. Società attiva

---

### 4.4 Adesione società a circuito

1. La società richiede l’adesione a un circuito
2. Email al proprietario del circuito
3. Conferma → società ammessa al circuito

Questo sostituisce l’affiliazione federale tradizionale.

---

### 4.5 Inserimento e validazione partite

Per registrare una partita servono:

* giocatore A
* giocatore B
* società
* circuito
* risultato

Workflow:

1. Inserimento risultato
2. Invio email a:

    * giocatore A
    * giocatore B
    * presidente della società
3. **Tripla conferma**
4. La partita diventa certificata
5. Aggiornamento Elo

Senza tre conferme → la partita **non esiste**.

---

## 5. Modello dati (concettuale)

Entità principali:

* circuits
* clubs
* players
* circuit_club (adesioni)
* matches
* ratings (player × circuit)
* confirmations (workflow unificato)

Tutte le conferme (creazioni, adesioni, partite) usano **la stessa tabella di confirmation**.

---

## 6. Calcolo del rating

### 6.1 Formula

Elo classico:

* Expected score standard
* Aggiornamento simmetrico

---

### 6.2 Fattore K (stile FIDE)

Regola ufficiale OpenElo:

* **K = 40** → meno di 30 partite nel circuito
* **K = 20** → rating < 2200
* **K = 10** → rating ≥ 2200

Caratteristiche:

* identico al feeling FIDE
* determinato **per circuito**
* nessun moltiplicatore esotico

---

## 7. Sicurezza e anti-abuso

Il sistema è protetto da:

* costo sociale della validazione (presidenti)
* isolamento dei circuiti
* rating non trasferibile
* append-only delle partite

Un circuito finto produce rating senza valore esterno.

La reputazione emerge naturalmente.

---

## 8. Cosa OpenELO NON è

* non è un rating FIDE
* non genera titoli
* non pretende di misurare la forza assoluta

È uno strumento per:

* seeding
* ranking locali
* tornei amatoriali
* circuiti indipendenti

---

## 9. Filosofia del progetto

OpenElo è:

* federativo ma bottom-up
* decentralizzato ma ordinato
* semplice ma matematicamente onesto

> **La fiducia non è imposta: è scelta.**

---

## 10. Sintesi finale

OpenElo è un **ecosistema di rating Elo locali**, governati da comunità, certificati via email, senza autorità centrale e con regole chiare.

Un’alternativa leggera, credibile e moderna ai circuiti federali tradizionali.
