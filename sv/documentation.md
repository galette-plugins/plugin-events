---
title: Dokumentation
description: Hantera evenemang och bokningar
---

Insticksmodulen ger

* evenemangshantering,
* möjlighet att koppla aktiviteter till evenemang,
* bokningshantering,
* en kalender med evenemang för kalenderprogram,
* en offentlig sida som listar publicerade evenemang.

## Installation

Hämta först insticksmodulen:

* [Hämta senaste
  Events-insticksmodulen!](https://github.com/galette-plugins/plugin-events/releases/latest)
* [Hämta nattbygget av
  Events-insticksmodulen!](https://galette.eu/download/plugins/galette-plugin-events-dev.tar.bz2)

Packa upp det hämtade arkivet i Galettes katalog `plugins`. Under Linux kan du
till exempel ersätta `{url}` och `{version}` med rätt värden:

```bash
$ cd /var/www/html/galette/plugins
$ wget {url}
$ tar xjvf galette-plugin-events-{version}.tar.bz2
```

## Initiera databasen

Insticksmodulen behöver flera tabeller i databasen för att fungera. Se [Galettes
gränssnitt för
insticksmoduler](https://doc.galette.eu/en/master/plugins/index.html#plugins-managment).

Klart, Events-insticksmodulen är installerad :)

## Använda insticksmodulen

När insticksmodulen installerats läggs gruppen `Events` till i Galettes meny när
en användare är inloggad. Möjligheterna varierar med användarens profil, till
exempel vanlig medlem, gruppansvarig eller administratör.

### Aktiviteter

Du kan definiera så många aktiviteter du vill och koppla dem till ett evenemang.
En aktivitet kan vara en ordnad utflykt, en måltid, ett boende och så vidare.

![Listan över aktiviteter](images/list_activities.png)

En aktivitet består av ett namn, en status och en valfri kommentar.

Klicka på länken ”Ny aktivitet” för att lägga till en:

![Formuläret för en ny aktivitet](images/new_activity.png)

### Evenemang

Evenemang är insticksmodulens huvudsyfte. Du kan ange bland annat namn, start-
och slutdatum samt plats.

![Formuläret för ett nytt evenemang](images/new_event.png)

Namn, startdatum och ort är obligatoriska. Alla andra uppgifter är valfria.

**Sammanfattning** presenterar evenemanget kort i listor och på offentliga
sidor. Om den är tom används början av kommentaren. **Kommentar** visas i sin
helhet i evenemangsdetaljerna.

Avsnittet **När** anger evenemangets datum och tider. Markera **Hela dagen** för
ett evenemang utan klockslag. Tidsfälten döljs då och tidigare angivna tider
ignoreras. Annars är tiderna också valfria:

* **Ingen starttid**: evenemanget pågår hela dagar från startdatum till
  slutdatum,
* **Endast starttid**: evenemanget visas vid starttiden, utan sluttid,
* **Start- och sluttid**: för ett endagsevenemang får sluttiden inte vara före
  starttiden.

En sluttid utan starttid godtas inte. **Visas som** visar medan du skriver
perioden som den kommer att visas i listor, kalendern och på offentliga sidor.

> **Obs** — Tider, sammanfattning och valet ”Vem kan se det” tillkom i version
> 3.0.0.

Avsnittet **Vem kan se det** anger vilka som har tillgång till evenemanget:

![Vilka som kan se ett evenemang](images/event_visibility.png)

* **Alla medlemmar**: evenemanget är tillgängligt för alla medlemmar,
* **En grupp**: bara medlemmar och ansvariga i den valda gruppen och dess
  undergrupper får åtkomst,
* **Offentligt**: evenemanget är tillgängligt för alla medlemmar och publiceras
  även på Galettes offentliga sidor. Se [Offentliga evenemang](#public-events).

> Obs
> 
> Gruppansvariga får inte detta val. De måste välja en av sina grupper och kan
> inte publicera evenemang.

Du kan koppla en eller flera aktiviteter till varje evenemang och ange om var
och en är tillgänglig, otillgänglig eller obligatorisk. Välj aktiviteten och
klicka på knappen för att lägga till den.

![Aktiviteter kopplade till ett evenemang](images/event_activities.png)

> **Varning**
> 
> När en aktivitet läggs till eller tas bort läses sidan in på nytt och du
> ombeds fylla i obligatoriska uppgifter. Evenemanget **sparas inte** under
> denna åtgärd, vilket också anges varje gång.
> 
> Se till att spara evenemanget :)

I evenemangslistan kan du redigera och ta bort poster, öppna bokningslistan,
exportera bokningar som CSV eller hämta evenemanget för kalenderprogram.
Datumkolumnen visar hela perioden, med tider om sådana finns.

![Listan över evenemang](images/events_list.png)

### Kalender

Menyposten `Kalender` visar de evenemang du får se, per månad eller i dags-,
vecko- och månadslistor. För medlemmar visas även tidigare och stängda evenemang
som saknas i evenemangslistan. Klicka på ett evenemang för detaljer:

![Ett evenemang i kalendern](images/calendar_event.png)

Därifrån kan du redigera evenemanget om du har behörighet, lägga till en bokning
eller hämta evenemanget.

### Kalenderprogram

Evenemang kan läggas till i kalenderprogram som Thunderbird, Google Kalender,
Outlook eller telefonens kalender med iCalendar-formatet (`.ics`-filer).

> **Obs** — Tillkom i version 3.0.0.

#### Hämta ett evenemang

Använd hämtningsikonen i evenemangslistan eller knappen **Hämta** i kalenderns
evenemangsdetaljer. Du får en `.ics`-fil att öppna eller importera i
kalenderprogrammet. Den innehåller datum, tider, plats, kommentar, erbjudna
aktiviteter och en bokningslänk.

Ett hämtat evenemang är en kopia. Det ändras inte i kalenderprogrammet om
evenemanget ändras i Galette. Hämta det igen eller prenumerera i stället.

#### Prenumerera på evenemang

En prenumeration håller kalenderprogrammet uppdaterat automatiskt. Använd
knappen **Prenumerera** på kalendersidan för att lägga till prenumerationen i
standardprogrammet. Första gången skapas din personliga prenumerationsadress.

Pilen bredvid knappen ger andra alternativ:

![Prenumerationsalternativ](images/calendar_subscription.png)

* **Kopiera min prenumerationsadress** för att lägga till den manuellt som
  kalenderprenumeration, ibland kallad ”kalender från internet” eller ”ny
  kalender från URL” i programmet,
* **Ändra min prenumerationsadress…**, se nedan,
* **Hur prenumererar jag?** förklarar hur du prenumererar från de vanligaste
  kalenderprogrammen:

![Så prenumererar du](images/subscription_help.png)

Prenumerationen innehåller samma evenemang som din kalender: de som inte är
gruppbegränsade, dina gruppers evenemang och dem du bokat, även stängda.
Evenemang som slutade för mer än ett år sedan utelämnas. Texterna är på ditt
språk.

Kalenderprogram uppdaterar prenumerationer enligt sina egna scheman. Galette
begär uppdatering varje timme, men vissa program gör det mer sällan. Google
Kalender kan behöva upp till ett dygn.

> **Varning**
> 
> Prenumerationsadressen är personlig. Alla som känner till den kan se dina
> evenemang utan inloggning. Om den röjts använder du **Ändra min
> prenumerationsadress…**. När du bekräftar slutar den gamla adressen genast
> fungera och du måste prenumerera igen med den nya.

Adressen slutar också fungera när medlemskontot inaktiveras.
Superadministratören är ingen medlem och har ingen prenumeration.

#### Tider och tidszon

Tider lämnas till kalenderprogram i universell tid (UTC), omräknade från
serverns tidszon. Varje program visar dem sedan i sin egen tidszon. Om tiderna
förskjuts i kalenderprogrammen är serverns PHP-tidszon (inställningen
`date.timezone`) förmodligen inte föreningens. Be webbhotellet eller
administratören rätta den.

### Bokningar

Bokningar kan registreras för varje evenemang. Vanliga medlemmar och
gruppansvariga är begränsade till sina gruppers evenemang eller sådana som inte
är gruppbegränsade.

En ny bokning kan läggas till via menyn ”Ny bokning” eller evenemangets
bokningslista.

![Formuläret för en ny bokning](images/new_booking.png)

Bokningarna stängs när evenemanget markerats som stängt eller startdatumet
passerat. Administratörer och personal kan alltid lägga till bokningar.

Aktivitetslistan hämtas från evenemanget. Obligatoriska aktiviteter måste
markeras vid bokning.

![Listan över bokningar](images/bookings_list.png)

Du kan filtrera bokningslistan efter evenemang, betalningstyp eller
betalningsstatus. Sedan kan du skicka ett utskick till de bokade med Galettes
vanliga utskicksfunktion.

### Offentliga evenemang

Evenemang kan visas för personer som inte är inloggade på en offentlig sida med
en prenumeration för kalenderprogram som inte kräver konto.

> **Obs** — Tillkom i version 3.0.0.

Välj **Offentligt** i avsnittet **Vem kan se det** för att publicera ett
evenemang. Bara evenemang utan gruppbegränsning kan vara offentliga.
Gruppansvariga måste välja en av sina grupper och kan inte publicera evenemang.

När offentliga sidor är aktiverade får menyn en post `Events` som listar
kommande offentliga evenemang per månad med datum, ort, sammanfattning och
aktiviteter. Bokningar och deltagare visas aldrig. Knappen **Kalender** visar
dem i en kalender och sidan minns ditt val.

![Sidan för offentliga evenemang](images/public_events.png)

Klicka på ett evenemangsnamn för att se fullständig adress med kartlänk,
kommentar och aktiviteter. **Lägg till i min kalender** hämtar evenemanget för
kalenderprogram utan konto.

![Detaljer om ett offentligt evenemang](images/public_event_details.png)

Knappen **Prenumerera** lägger till alla offentliga evenemang i ett
kalenderprogram och håller dem uppdaterade. Pilen låter dig kopiera
prenumerationsadressen eller visar hur du prenumererar. Adressen är inte
personlig utan samma för alla.

Vilka som får se sidan och prenumerationen anges tillsammans med övriga
offentliga sidors synlighet i Galettes inställningar. **Events** följer
standardsynligheten om du inte ändrar den. Se [vilka som får se offentliga
sidor](https://doc.galette.eu/en/master/usermanual/public_pages.html#who-can-see-them).
