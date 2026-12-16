// PostMap — тестовые письма для демо-версии (только для демо; настоящее приложение этот файл не загружает).
// Всё вымышлено: организации, имена, адреса, номера, суммы (демо лежит по открытой ссылке — никаких настоящих фирм). Даты — смещение в днях от СЕГОДНЯ: demo-api.js каждый день сдвигает тестовые письма, сроки не устаревают.
// Тексты объяснений — на всех 6 языках, чтобы переключение языка и «Перевести» выглядели как в жизни.
// Порядок полей в t[язык]: s — тема, sum — краткое содержание, r — почему эта папка,
// a/d/m/f — подписи сумм / сроков / встреч / номеров (по порядку, как в amounts/deadlines/appointments/refs).

export const DEMO_USER_NAME = 'Jan';

export const TEMPLATES = {
  tax: {
    sender: 'Belastingkantoor Voorbeeld', doc_type: 'tax', folder: 'taxes', confidence: 0.97, letter_lang: 'nl', date: -6, pages: ['tax.svg'],
    amounts: [1248], deadlines: [[2, 'payment']], appointments: [], refs: ['1234.56.789.H.76', '0000 1234 5678 9012'],
    t: {
      nl: { s: 'Voorlopige aanslag 2027', sum: 'Belastingkantoor Voorbeeld verwacht dat je over 2027 inkomstenbelasting moet betalen. Betaal € 1.248 vóór de uiterste datum en vermeld het betalingskenmerk.', r: 'Brief van Belastingkantoor Voorbeeld over inkomstenbelasting.', a: ['Te betalen'], d: ['Uiterste betaaldatum'], m: [], f: ['Aanslagnummer', 'Betalingskenmerk'] },
      en: { s: 'Provisional tax assessment 2027', sum: 'The tax office expects you to owe income tax for 2027. Pay €1,248 before the deadline and include the payment reference.', r: 'Letter from the Dutch tax office about income tax.', a: ['Amount due'], d: ['Payment deadline'], m: [], f: ['Assessment number', 'Payment reference'] },
      pl: { s: 'Wstępny wymiar podatku za 2027', sum: 'Urząd skarbowy (Belastingkantoor Voorbeeld) przewiduje, że za 2027 rok zapłacisz podatek dochodowy. Zapłać 1248 € przed terminem i podaj numer płatności (betalingskenmerk).', r: 'List z holenderskiego urzędu skarbowego w sprawie podatku dochodowego.', a: ['Do zapłaty'], d: ['Termin płatności'], m: [], f: ['Numer decyzji', 'Numer płatności'] },
      ru: { s: 'Предварительный налог за 2027 год', sum: 'Налоговая (Belastingkantoor Voorbeeld) считает, что за 2027 год вы должны заплатить подоходный налог. Оплатите 1248 € до указанной даты и укажите платёжный код (betalingskenmerk).', r: 'Письмо от налоговой службы Нидерландов о подоходном налоге.', a: ['К оплате'], d: ['Оплатить до'], m: [], f: ['Номер начисления', 'Платёжный код'] },
      uk: { s: 'Попередній податок за 2027 рік', sum: 'Податкова (Belastingkantoor Voorbeeld) вважає, що за 2027 рік ви маєте сплатити податок на доходи. Сплатіть 1248 € до вказаної дати й зазначте платіжний код (betalingskenmerk).', r: 'Лист від податкової служби Нідерландів щодо податку на доходи.', a: ['До сплати'], d: ['Сплатити до'], m: [], f: ['Номер нарахування', 'Платіжний код'] },
      tr: { s: '2027 geçici vergi tarhiyatı', sum: 'Vergi dairesi (Belastingkantoor Voorbeeld), 2027 yılı için gelir vergisi ödemeniz gerektiğini düşünüyor. 1.248 €\'yu son tarihten önce ödeyin ve ödeme referansını (betalingskenmerk) yazın.', r: 'Hollanda vergi dairesinden gelir vergisiyle ilgili mektup.', a: ['Ödenecek tutar'], d: ['Son ödeme tarihi'], m: [], f: ['Tarhiyat numarası', 'Ödeme referansı'] },
    },
  },
  internet: {
    sender: 'NetStroom Internet', doc_type: 'subscription', folder: 'other', confidence: 0.82, letter_lang: 'nl', date: -4, pages: ['internet.svg'],
    amounts: [54.95], deadlines: [[3, 'payment']], appointments: [], refs: ['40012345', 'F-2026-118402'],
    t: {
      nl: { s: 'Factuur internet en tv', sum: 'Maandfactuur van NetStroom: € 54,95. Het bedrag wordt automatisch afgeschreven, je hoeft zelf niets te doen.', r: 'Maandelijkse factuur voor een abonnement.', a: ['Totaal'], d: ['Automatische afschrijving'], m: [], f: ['Klantnummer', 'Factuurnummer'] },
      en: { s: 'Internet and TV invoice', sum: 'Monthly invoice from NetStroom: €54.95. It will be debited automatically, so there is nothing you need to do.', r: 'Monthly invoice for a subscription.', a: ['Total'], d: ['Direct debit'], m: [], f: ['Customer number', 'Invoice number'] },
      pl: { s: 'Faktura za internet i telewizję', sum: 'Miesięczna faktura od NetStroom: 54,95 €. Kwota zostanie pobrana automatycznie — nie musisz nic robić.', r: 'Miesięczna faktura za abonament.', a: ['Razem'], d: ['Automatyczne pobranie'], m: [], f: ['Numer klienta', 'Numer faktury'] },
      ru: { s: 'Счёт за интернет и ТВ', sum: 'Ежемесячный счёт от NetStroom: 54,95 €. Сумма спишется автоматически — делать ничего не нужно.', r: 'Ежемесячный счёт за подписку.', a: ['Итого'], d: ['Автосписание'], m: [], f: ['Номер клиента', 'Номер счёта'] },
      uk: { s: 'Рахунок за інтернет і ТБ', sum: 'Щомісячний рахунок від NetStroom: 54,95 €. Сума спишеться автоматично — нічого робити не треба.', r: 'Щомісячний рахунок за підписку.', a: ['Разом'], d: ['Автосписання'], m: [], f: ['Номер клієнта', 'Номер рахунку'] },
      tr: { s: 'İnternet ve TV faturası', sum: 'NetStroom\'dan aylık fatura: 54,95 €. Tutar otomatik olarak çekilecek, sizin bir şey yapmanıza gerek yok.', r: 'Bir abonelik için aylık fatura.', a: ['Toplam'], d: ['Otomatik ödeme'], m: [], f: ['Müşteri numarası', 'Fatura numarası'] },
    },
  },
  webshop: {
    sender: 'TechWinkel Online', doc_type: 'receipt', folder: 'purchases', confidence: 0.93, letter_lang: 'nl', date: -12, pages: ['webshop.svg'],
    amounts: [549], deadlines: [], appointments: [], refs: ['9876543'], warranty: 718,
    t: {
      nl: { s: 'Wasmachine: factuur en garantie', sum: 'De wasmachine (€ 549) is al betaald. Bewaar deze brief: het is ook je garantiebewijs, 2 jaar garantie.', r: 'Factuur voor een gekocht product met garantie.', a: ['Totaal betaald'], d: [], m: [], f: ['Bestelnummer'] },
      en: { s: 'Washing machine: invoice and warranty', sum: 'The washing machine (€549) is already paid. Keep this letter — it is also your proof of warranty (2 years).', r: 'Invoice for a purchased product with a warranty.', a: ['Total paid'], d: [], m: [], f: ['Order number'] },
      pl: { s: 'Pralka: faktura i gwarancja', sum: 'Pralka (549 €) jest już opłacona. Zachowaj ten list — to także dowód gwarancji (2 lata).', r: 'Faktura za kupiony produkt z gwarancją.', a: ['Zapłacono razem'], d: [], m: [], f: ['Numer zamówienia'] },
      ru: { s: 'Стиральная машина: счёт и гарантия', sum: 'Стиральная машина (549 €) уже оплачена. Сохраните это письмо — это и гарантийный талон, гарантия 2 года.', r: 'Счёт за купленный товар с гарантией.', a: ['Оплачено'], d: [], m: [], f: ['Номер заказа'] },
      uk: { s: 'Пральна машина: рахунок і гарантія', sum: 'Пральну машину (549 €) уже оплачено. Збережіть цей лист — це також гарантійний талон, гарантія 2 роки.', r: 'Рахунок за придбаний товар із гарантією.', a: ['Сплачено'], d: [], m: [], f: ['Номер замовлення'] },
      tr: { s: 'Çamaşır makinesi: fatura ve garanti', sum: 'Çamaşır makinesinin (549 €) ödemesi yapılmış. Bu mektubu saklayın; aynı zamanda garanti belgenizdir (2 yıl).', r: 'Garantili, satın alınmış bir ürünün faturası.', a: ['Ödenen toplam'], d: [], m: [], f: ['Sipariş numarası'] },
    },
  },
  quote: {
    sender: 'Kwastwerk Schilders', doc_type: 'quote', folder: 'quotes', confidence: 0.9, letter_lang: 'nl', date: -5, pages: ['quote-1.svg', 'quote-2.svg'],
    amounts: [3450], deadlines: [[10, 'response']], appointments: [], refs: ['OF-2026-031'], offer: 10,
    t: {
      nl: { s: 'Offerte buitenschilderwerk', sum: 'Kwastwerk Schilders biedt aan de kozijnen en deuren buiten te schilderen voor € 3.450 incl. btw. De offerte is 10 dagen geldig; laat vóór die datum weten of je akkoord gaat.', r: 'Een prijsaanbod dat je nog niet hebt geaccepteerd.', a: ['Totaal incl. btw'], d: ['Reageren vóór'], m: [], f: ['Offertenummer'] },
      en: { s: 'Quote for exterior painting', sum: 'Kwastwerk Schilders offers to paint the outside window frames and doors for €3,450 incl. VAT. The quote is valid for 10 days — reply before then if you agree.', r: 'A price offer you have not accepted yet.', a: ['Total incl. VAT'], d: ['Reply by'], m: [], f: ['Quote number'] },
      pl: { s: 'Oferta na malowanie z zewnątrz', sum: 'Firma malarska Kwastwerk proponuje pomalowanie z zewnątrz ram okiennych i drzwi za 3450 € z VAT. Oferta jest ważna 10 dni — jeśli się zgadzasz, odpowiedz przed tym terminem.', r: 'Oferta cenowa, której jeszcze nie przyjęto.', a: ['Razem z VAT'], d: ['Odpowiedź do'], m: [], f: ['Numer oferty'] },
      ru: { s: 'Предложение: покраска снаружи', sum: 'Малярная фирма Kwastwerk предлагает покрасить снаружи оконные рамы и двери за 3450 € с НДС. Предложение действует 10 дней — если согласны, ответьте до этой даты.', r: 'Ценовое предложение, которое вы ещё не приняли.', a: ['Итого с НДС'], d: ['Ответить до'], m: [], f: ['Номер предложения'] },
      uk: { s: 'Пропозиція: фарбування ззовні', sum: 'Малярна фірма Kwastwerk пропонує пофарбувати ззовні віконні рами й двері за 3450 € з ПДВ. Пропозиція дійсна 10 днів — якщо згодні, дайте відповідь до цієї дати.', r: 'Цінова пропозиція, яку ви ще не прийняли.', a: ['Разом з ПДВ'], d: ['Відповісти до'], m: [], f: ['Номер пропозиції'] },
      tr: { s: 'Dış cephe boya teklifi', sum: 'Kwastwerk boya firması, dış pencere kasalarını ve kapıları KDV dahil 3.450 €\'ya boyamayı teklif ediyor. Teklif 10 gün geçerli; kabul ediyorsanız bu tarihten önce bildirin.', r: 'Henüz kabul etmediğiniz bir fiyat teklifi.', a: ['KDV dahil toplam'], d: ['Son yanıt tarihi'], m: [], f: ['Teklif numarası'] },
    },
  },
  lease: {
    sender: 'AutoLease Voorbeeld', doc_type: 'lease', folder: 'lease', confidence: 0.95, letter_lang: 'nl', date: -2, pages: ['lease.svg'],
    amounts: [389], deadlines: [[12, 'payment']], appointments: [], refs: ['LC-2024-0577'],
    t: {
      nl: { s: 'Leasefactuur van deze maand', sum: 'Maandtermijn voor je leaseauto: € 389. Het bedrag wordt automatisch afgeschreven.', r: 'Factuur van een leasemaatschappij.', a: ['Totaal'], d: ['Automatische afschrijving'], m: [], f: ['Contractnummer'] },
      en: { s: 'This month\'s lease invoice', sum: 'Monthly payment for your lease car: €389. It will be debited automatically.', r: 'Invoice from a car lease company.', a: ['Total'], d: ['Direct debit'], m: [], f: ['Contract number'] },
      pl: { s: 'Faktura leasingowa za ten miesiąc', sum: 'Miesięczna rata za samochód w leasingu: 389 €. Kwota zostanie pobrana automatycznie.', r: 'Faktura od firmy leasingowej.', a: ['Razem'], d: ['Automatyczne pobranie'], m: [], f: ['Numer umowy'] },
      ru: { s: 'Счёт за лизинг за этот месяц', sum: 'Ежемесячный платёж за машину в лизинге: 389 €. Сумма спишется автоматически.', r: 'Счёт от лизинговой компании.', a: ['Итого'], d: ['Автосписание'], m: [], f: ['Номер договора'] },
      uk: { s: 'Рахунок за лізинг за цей місяць', sum: 'Щомісячний платіж за авто в лізингу: 389 €. Сума спишеться автоматично.', r: 'Рахунок від лізингової компанії.', a: ['Разом'], d: ['Автосписання'], m: [], f: ['Номер договору'] },
      tr: { s: 'Bu ayın leasing faturası', sum: 'Leasing aracınız için aylık taksit: 389 €. Tutar otomatik olarak çekilecek.', r: 'Bir leasing şirketinden fatura.', a: ['Toplam'], d: ['Otomatik ödeme'], m: [], f: ['Sözleşme numarası'] },
    },
  },
  gemeente: {
    sender: 'Gemeente Voorbeeldstad', doc_type: 'appointment', folder: 'other', confidence: 0.88, letter_lang: 'nl', date: -3, pages: ['gemeente.svg'],
    amounts: [84.3], deadlines: [], appointments: [[5, '10:30', '10:45', 'Stadsloket Centrum, Raadhuisplein 1, Voorbeeldstad']], refs: [],
    t: {
      nl: { s: 'Afspraak: paspoort aanvragen', sum: 'Je hebt een afspraak bij het Stadsloket om een paspoort aan te vragen. Neem je oude paspoort of ID-kaart en een pasfoto mee; je betaalt € 84,30 met pin.', r: 'Brief van de gemeente over een afspraak.', a: ['Kosten paspoort'], d: [], m: ['Paspoort aanvragen'], f: [] },
      en: { s: 'Appointment: passport application', sum: 'You have an appointment at the city office (Stadsloket) to apply for a passport. Bring your old passport or ID card and one passport photo; you pay €84.30 by card.', r: 'Letter from the municipality about an appointment.', a: ['Passport fee'], d: [], m: ['Passport application'], f: [] },
      pl: { s: 'Wizyta: wniosek o paszport', sum: 'Masz umówioną wizytę w urzędzie miasta (Stadsloket), aby złożyć wniosek o paszport. Weź stary paszport lub dowód osobisty i jedno zdjęcie; za paszport płacisz kartą 84,30 €.', r: 'List z gminy w sprawie wizyty.', a: ['Opłata za paszport'], d: [], m: ['Wniosek o paszport'], f: [] },
      ru: { s: 'Запись: оформление паспорта', sum: 'Вы записаны в городской офис (Stadsloket) на оформление паспорта. Возьмите старый паспорт или ID-карту и одно фото; оплата 84,30 € картой.', r: 'Письмо от муниципалитета о записи на приём.', a: ['Стоимость паспорта'], d: [], m: ['Оформление паспорта'], f: [] },
      uk: { s: 'Запис: оформлення паспорта', sum: 'Вас записано до міського офісу (Stadsloket) на оформлення паспорта. Візьміть старий паспорт або ID-картку й одне фото; оплата 84,30 € карткою.', r: 'Лист від муніципалітету про запис на прийом.', a: ['Вартість паспорта'], d: [], m: ['Оформлення паспорта'], f: [] },
      tr: { s: 'Randevu: pasaport başvurusu', sum: 'Pasaport başvurusu için belediye ofisinde (Stadsloket) randevunuz var. Eski pasaportunuzu veya kimlik kartınızı ve bir vesikalık fotoğraf getirin; 84,30 € kartla ödenir.', r: 'Belediyeden randevu hakkında mektup.', a: ['Pasaport ücreti'], d: [], m: ['Pasaport başvurusu'], f: [] },
    },
  },
  romashka: {
    sender: 'Школа «Ромашка»', doc_type: 'invoice', folder: 'other', confidence: 0.86, letter_lang: 'ru', date: -20, pages: ['romashka.svg'],
    amounts: [180], deadlines: [[-3, 'payment']], appointments: [], refs: ['2026-047'],
    t: {
      nl: { s: 'Rekening schoolgeld, 2e semester', sum: 'De Russische zaterdagschool ‘Romasjka’ vraagt € 180 voor het tweede semester (lessen en boeken). De betaaldatum is al voorbij — betaal zo snel mogelijk.', r: 'Rekening van een school; past niet in de andere mappen.', a: ['Totaal te betalen'], d: ['Betalen vóór'], m: [], f: ['Rekeningnummer'] },
      en: { s: 'School fee invoice, 2nd term', sum: 'The Russian Saturday school “Romashka” asks for €180 for the second term (lessons and books). The payment date has already passed — pay as soon as possible.', r: 'Invoice from a school; it does not fit the other folders.', a: ['Total due'], d: ['Pay by'], m: [], f: ['Invoice number'] },
      pl: { s: 'Rachunek za szkołę, 2. semestr', sum: 'Rosyjska szkoła sobotnia „Romaszka” prosi o 180 € za drugi semestr (zajęcia i podręczniki). Termin płatności już minął — zapłać jak najszybciej.', r: 'Rachunek ze szkoły; nie pasuje do innych folderów.', a: ['Razem do zapłaty'], d: ['Zapłać do'], m: [], f: ['Numer rachunku'] },
      ru: { s: 'Счёт за обучение, 2-й семестр', sum: 'Субботняя школа «Ромашка» просит оплатить 180 € за второй семестр (занятия и учебники). Срок оплаты уже прошёл — оплатите как можно скорее.', r: 'Счёт от школы; не подходит к другим папкам.', a: ['Итого к оплате'], d: ['Оплатить до'], m: [], f: ['Номер счёта'] },
      uk: { s: 'Рахунок за навчання, 2-й семестр', sum: 'Суботня школа «Ромашка» просить сплатити 180 € за другий семестр (заняття й підручники). Термін оплати вже минув — сплатіть якнайшвидше.', r: 'Рахунок від школи; не підходить до інших папок.', a: ['Разом до сплати'], d: ['Сплатити до'], m: [], f: ['Номер рахунку'] },
      tr: { s: 'Okul ücreti faturası, 2. dönem', sum: 'Rusça cumartesi okulu “Romaşka”, ikinci dönem (dersler ve kitaplar) için 180 € istiyor. Son ödeme tarihi geçti; en kısa sürede ödeyin.', r: 'Bir okuldan fatura; diğer klasörlere uymuyor.', a: ['Ödenecek toplam'], d: ['Son ödeme'], m: [], f: ['Fatura numarası'] },
    },
  },
  energy: {
    sender: 'Energiehuis Voorbeeld', doc_type: 'utility', folder: 'purchases', confidence: 0.55, alternatives: ['other', 'receipts'], letter_lang: 'nl', date: -1, pages: ['energy.svg'],
    amounts: [86.4], deadlines: [[20, 'other']], appointments: [], refs: ['EH-778812'],
    t: {
      nl: { s: 'Jaarafrekening energie: je krijgt geld terug', sum: 'Je hebt minder stroom en gas verbruikt dan verwacht en krijgt € 86,40 terug. Je nieuwe maandbedrag wordt € 112.', r: 'Jaarafrekening van een energieleverancier — past bij meer dan één map.', a: ['Je krijgt terug'], d: ['Nieuw maandbedrag gaat in'], m: [], f: ['Klantnummer'] },
      en: { s: 'Annual energy bill: money back', sum: 'You used less electricity and gas than expected and get €86.40 back. Your new monthly amount will be €112.', r: 'Annual statement from an energy supplier — fits more than one folder.', a: ['Refund'], d: ['New monthly amount starts'], m: [], f: ['Customer number'] },
      pl: { s: 'Roczne rozliczenie energii: zwrot pieniędzy', sum: 'Zużycie prądu i gazu było niższe, niż zakładano — dostaniesz zwrot 86,40 €. Nowa rata miesięczna wyniesie 112 €.', r: 'Roczne rozliczenie od dostawcy energii — pasuje do więcej niż jednego folderu.', a: ['Zwrot'], d: ['Nowa rata od'], m: [], f: ['Numer klienta'] },
      ru: { s: 'Годовой расчёт за энергию: вам вернут деньги', sum: 'Вы израсходовали меньше электричества и газа, чем ожидалось, и получите обратно 86,40 €. Новый ежемесячный платёж — 112 €.', r: 'Годовой расчёт от поставщика энергии — подходит к нескольким папкам.', a: ['Вернут'], d: ['Новый платёж с'], m: [], f: ['Номер клиента'] },
      uk: { s: 'Річний розрахунок за енергію: вам повернуть гроші', sum: 'Ви використали менше електрики й газу, ніж очікувалося, і отримаєте назад 86,40 €. Новий щомісячний платіж — 112 €.', r: 'Річний розрахунок від постачальника енергії — підходить до кількох папок.', a: ['Повернуть'], d: ['Новий платіж з'], m: [], f: ['Номер клієнта'] },
      tr: { s: 'Yıllık enerji hesabı: para iadesi', sum: 'Beklenenden az elektrik ve gaz kullandınız; 86,40 € geri alacaksınız. Yeni aylık tutarınız 112 € olacak.', r: 'Bir enerji şirketinden yıllık hesap — birden fazla klasöre uyuyor.', a: ['İade'], d: ['Yeni aylık tutar başlıyor'], m: [], f: ['Müşteri numarası'] },
    },
  },
  bouwmarkt: {
    sender: 'Bouwmarkt Voorbeeld', doc_type: 'receipt', folder: 'receipts', confidence: 0.94, letter_lang: 'nl', date: -1, pages: ['bouwmarkt.svg'],
    amounts: [47.85], deadlines: [], appointments: [], refs: [],
    t: {
      nl: { s: 'Kassabon bouwmarkt', sum: 'Kassabon van Bouwmarkt Voorbeeld: verf, kwasten en tape voor € 47,85, betaald met pin. Ruilen kan binnen 30 dagen.', r: 'Kassabon van iets wat al betaald is.', a: ['Totaal (pin)'], d: [], m: [], f: [] },
      en: { s: 'Hardware store receipt', sum: 'Receipt from Bouwmarkt Voorbeeld: paint, brushes and tape for €47.85, paid by card. Returns possible within 30 days.', r: 'Receipt for something already paid.', a: ['Total (card)'], d: [], m: [], f: [] },
      pl: { s: 'Paragon z marketu budowlanego', sum: 'Paragon z Bouwmarkt Voorbeeld: farba, pędzle i taśma za 47,85 €, zapłacono kartą. Zwrot możliwy w ciągu 30 dni.', r: 'Paragon za coś, co jest już opłacone.', a: ['Razem (karta)'], d: [], m: [], f: [] },
      ru: { s: 'Чек из строительного магазина', sum: 'Чек из Bouwmarkt Voorbeeld: краска, кисти и малярный скотч на 47,85 €, оплачено картой. Вернуть товар можно в течение 30 дней.', r: 'Чек за уже оплаченную покупку.', a: ['Итого (карта)'], d: [], m: [], f: [] },
      uk: { s: 'Чек із будівельного магазину', sum: 'Чек із Bouwmarkt Voorbeeld: фарба, пензлі та малярна стрічка на 47,85 €, оплачено карткою. Повернути товар можна протягом 30 днів.', r: 'Чек за вже оплачену покупку.', a: ['Разом (картка)'], d: [], m: [], f: [] },
      tr: { s: 'Yapı market fişi', sum: 'Bouwmarkt Voorbeeld fişi: boya, fırçalar ve bant, toplam 47,85 €, kartla ödendi. 30 gün içinde iade edilebilir.', r: 'Ödemesi yapılmış bir alışverişin fişi.', a: ['Toplam (kart)'], d: [], m: [], f: [] },
    },
  },
};

/** Какие письма появляются при первом запуске (порядок = порядок создания). */
export const SEED = ['bouwmarkt', 'romashka', 'webshop', 'quote', 'gemeente', 'internet', 'lease', 'tax', 'energy'];

/** Какой «результат ИИ» получает новое загруженное письмо (случайно из этого списка). */
export const UPLOAD_POOL = ['internet', 'webshop', 'energy', 'quote', 'romashka', 'bouwmarkt', 'lease'];

/** Текст письма на языке оригинала (как на картинке). {{D:±n}} — дата: сегодня ± n дней (для загруженных писем — день загрузки ± n). */
export const FULL_TEXT = {
  "tax": "Belastingkantoor Voorbeeld\nPostbus 0000, 0000 AA Voorbeeldstad\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nDatum: {{D:-6}}\nVoorlopige aanslag inkomstenbelasting 2027\nGeachte heer Jansen,\nU krijgt deze voorlopige aanslag omdat wij verwachten dat u over 2027 inkomstenbelasting moet betalen. Wij hebben het bedrag berekend met de gegevens die wij nu van u hebben.\nBetaal het bedrag vóór {{D:+2}}. Vermeld bij de betaling altijd het betalingskenmerk. Kloppen de gegevens niet? Pas dan uw voorlopige aanslag aan via het online belastingportaal.\nMet vriendelijke groet,\nDe inspecteur\nAanslagnummer: 1234.56.789.H.76\nBetalingskenmerk: 0000 1234 5678 9012\nTe betalen: € 1.248,00",
  "internet": "NetStroom Internet\nKlantenservice · Postbus 0000, 0000 AB Voorbeeldstad\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nFactuurdatum: {{D:-4}}\nUw factuur voor internet en tv\nBeste J. Jansen,\nHierbij ontvangt u uw maandelijkse factuur. Het bedrag wordt rond {{D:+3}} automatisch van uw rekening afgeschreven. U hoeft zelf niets te doen.\nZorg dat er op die dag genoeg saldo op uw rekening staat.\nKlantnummer: 40012345\nFactuurnummer: F-2026-118402\nInternet + tv (maand): € 49,95\nExtra zenderpakket: € 5,00\nTotaal: € 54,95",
  "webshop": "TechWinkel Online\nKlantenservice · Postbus 0000, 0000 AC Voorbeeldstad\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nDatum: {{D:-12}}\nFactuur en garantiebewijs — bestelling 9876543\nBedankt voor je bestelling!\nJe hebt al online betaald. Bewaar deze factuur goed: het is ook je garantiebewijs. Je hebt 2 jaar garantie, tot en met {{D:+718}}.\nWasmachine 8 kg, model WM-800: € 529,00\nBezorgen en aansluiten: € 20,00\nTotaal (betaald): € 549,00",
  "quote": "Kwastwerk Schilders\nKwastweg 3, 1000 AA Voorbeelddorp · KvK 00000000\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nVoorbeelddorp, {{D:-5}}\nOfferte buitenschilderwerk woning\nGeachte heer Jansen,\nNaar aanleiding van onze afspraak bij u thuis bieden wij u het volgende aan: het schilderen van alle buitenkozijnen, de voordeur en de achterdeur, inclusief schuren, plamuren en twee lagen verf.\nDeze offerte is geldig tot en met {{D:+10}}. Graag horen wij vóór die datum of u akkoord gaat.\nKozijnen voorgevel en achtergevel: € 2.150,00\nVoordeur en achterdeur: € 690,00\nMateriaal: € 610,00\nTotaal incl. 21% btw: € 3.450,00\nVoorwaarden: 30% bij akkoord, 70% na oplevering. 3 jaar garantie op het schilderwerk.",
  "lease": "AutoLease Voorbeeld\nLeasestraat 8, 0000 AD Voorbeeldstad\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nDatum: {{D:-2}}\nLeasefactuur — maandtermijn\nGeachte heer Jansen,\nHierbij ontvangt u de factuur voor de leasetermijn van uw auto met kenteken XX-000-X. Het bedrag wordt op {{D:+12}} automatisch afgeschreven.\nVragen over uw contract? Bel ons op werkdagen tussen 9 en 17 uur.\nContractnummer: LC-2024-0577\nLeasetermijn: € 321,49\nBtw 21%: € 67,51\nTotaal: € 389,00",
  "gemeente": "Gemeente Voorbeeldstad\nBurgerzaken · Postbus 0000, 0000 AE Voorbeeldstad\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nVoorbeeldstad, {{D:-3}}\nBevestiging van uw afspraak: paspoort aanvragen\nBeste meneer Jansen,\nU heeft een afspraak gemaakt om een paspoort aan te vragen.\nDatum: {{D:+5}}\nTijd: 10.30 – 10.45 uur\nPlaats: Stadsloket Centrum, Raadhuisplein 1, Voorbeeldstad\nNeem mee: uw huidige paspoort of identiteitskaart en één goedgekeurde pasfoto. U betaalt bij de balie met pin.\nKunt u niet komen? Zeg uw afspraak dan op tijd af.\nKosten paspoort: € 84,30",
  "romashka": "Школа «Ромашка»\nРусская субботняя школа · Voorbeeldplein 5, Voorbeeldstad\nГ-ну Я. Янсену\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nVoorbeeldstad, {{D:-20}}\nСчёт за обучение: второй семестр\nУважаемый Ян!\nБлагодарим вас за то, что ваш ребёнок учится в нашей школе. Направляем счёт за второй семестр (занятия по субботам, русский язык и литература).\nПросим оплатить счёт до {{D:-3}} переводом на счёт школы, указав номер счёта в назначении платежа.\nС уважением,\nадминистрация школы\nНомер счёта: 2026-047\nОбучение, 2-й семестр: € 165,00\nУчебники: € 15,00\nИтого к оплате: € 180,00",
  "energy": "Energiehuis Voorbeeld\nPostbus 0000, 0000 AF Voorbeeldstad\nDhr. J. Jansen\nVoorbeeldstraat 12\n0000 AB Voorbeeldstad\nDatum: {{D:-1}}\nUw jaarafrekening stroom en gas\nBeste J. Jansen,\nHierbij ontvangt u uw jaarafrekening. U heeft het afgelopen jaar minder verbruikt dan verwacht. Daarom krijgt u geld terug; wij storten het binnen 2 weken op uw rekening.\nUw nieuwe maandbedrag is € 112,00 en gaat in op {{D:+20}}.\nKlantnummer: EH-778812\nBetaalde termijnen: € 1.430,40\nWerkelijke kosten: € 1.344,00\nU krijgt terug: € 86,40",
  "bouwmarkt": "Bouwmarkt Voorbeeld\nIndustrieweg 21, Voorbeeldstad\nKassa 3 · {{D:-1}} 14:32\n\nKASSABON\nVerf wit 2,5 l: € 32,95\nKwastenset: € 9,95\nAfplaktape: € 4,95\nTotaal (pin): € 47,85"
};
