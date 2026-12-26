# Hakemlik Davet-Değerlendirme Takibi

[English](README.md) · **Türkçe**

**OJS 3.3** (3.3.0-14 ve üzeri) için genel eklenti. Değerlendirme davetini yanıtlamamış ya da daveti kabul edip değerlendirmesini göndermemiş hakemlere hatırlatma gönderir: hakem listesinden elle ya da kurallarla otomatik. Her denemeyi kayda alır.

- Sürüm 1.0.1.1 · Lisans GNU GPL v3 (`LICENSE`) · Geliştirici: OJS Services <info@ojs-services.com>
- OJS 3.3.0-22'de test edildi (PHP 8.2 ve PHP 7.4 sözdizimi). Kod PHP 7.3+ hedefler.

## Kurulum

1. Ayarlar → Web Sitesi → Eklentiler → **Yeni Eklenti Yükle**, `reviewerFollowUp-ojs3.3-1.0.1.1.tar.gz` dosyasını seçin.
2. Genel Eklentiler listesinde **Hakemlik Davet-Değerlendirme Takibi**'ni etkinleştirin.
3. İsteğe bağlı: otomatik hatırlatmaları açmak için eklentinin **Ayarlar** bağlantısını kullanın.

`config.inc.php` değişikliği, sunucu cron'u ya da dosya erişimi gerekmez. Klasörü `plugins/generic/reviewerFollowUp` altına kopyalamak da çalışır: eklenti etkinleştirildiğinde tablolarını ve e-posta şablonlarını kendisi kurar. Güncelleme: eklenti satırındaki **Yükselt** ile yeni paketi yükleyin.

## Elle hatırlatma

Değerlendirme aşaması → hakem satırını açın (▸) → **Hatırlatma Gönder**. Buton yalnızca hâlâ hakemi bekleyen atamalarda görünür: reddedilmemiş, iptal edilmemiş, tamamlanmamış ve güncel değerlendirme turunda. Pencerede davet, yanıt, kabul ve son tarihler ile son hatırlatma (bu eklentiden ya da OJS'ten) görünür. Şablon hakemin durumuna göre seçilir (davet yanıtlanmadı → `REVIEWER_FOLLOWUP_INVITE`, kabul edildi → `REVIEWER_FOLLOWUP_REVIEW`); konu ve metin düzenlenebilir. Devre dışı hakem hesaplarına gönderilmez. Gönderebilecek kişiler OJS'in kendi hakem araçlarıyla aynıdır (dergi yöneticileri, değerlendirme aşamasına atanmış alan editörleri ve asistanlar; gönderinin yazarı olan kullanıcı hiçbir zaman).

**Aynı pencerede son tarihi uzatma:** pencere geçerli son tarihi gösterir (davet yanıtlanmamışsa yanıt son tarihi, kabul edilmişse değerlendirme son tarihi). Son tarih geçmişse yeni bir tarih önerilir (bugün + eklenti ayarındaki gün sayısı, varsayılan 7) ve seçili gelir; geçmemişse "Son tarih aynı kalsın" seçili gelir. Yeni tarih seçerseniz:
- önce tarih kaydedilir, sonra e-posta gider; e-posta gitmezse yeni tarih kalır ve bu size bildirilir;
- konu ve metindeki eski tarih yenisiyle değiştirilir; metinde geçerli son tarih geçmiyorsa pencere bunu söyler, yeni tarihi metne siz ekleyebilirsiniz;
- yanıt son tarihi uzatılırsa değerlendirme son tarihi de aynı gün sayısı kadar kayar;
- geçmiş tarih kabul edilmez;
- "son tarihten kaç gün önce" kuralı yeni tarih için bir kez daha gidebilir;
- değişiklik gönderinin Etkinlik Kaydı'nda OJS'in kendi metniyle görünür;
- pencere açıkken hakem yanıt verirse hiçbir şey değişmez ve gönderilmez.

OJS'in kendi tarih düzenleme penceresi değişmez. Otomatik hatırlatmalar son tarihi hiçbir zaman değiştirmez.

**OJS'in kendi "Hatırlatma Gönder" bağlantısından farkı:** OJS bağlantısını yalnızca süre geçtikten sonra gösterir ve hakem daveti hiç yanıtlamamış olsa bile "değerlendirmeyi kabul ettiniz" metnini kullanır. Bu eklentinin butonu atama açık olduğu sürece kullanılabilir ve doğru metni seçer. OJS bağlantısına dokunulmaz; ikisi de kullanılabilir.

## Daha önce davet edilen hakemler

**Hakem Ekle** penceresinde, hakem listesinin üstündeki kutu bu gönderiye daha önce kimlerin davet edildiğini tur ve tarihiyle gösterir: yanıt vermeden kaldırıldı, kabul ettikten sonra iptal edildi, reddetti ya da değerlendirmeyi tamamladı. Bu hakemler listede de işaretlenir. Yalnız bilgi içindir: eklenti seçimi engellemez. Ret, iptal ve tamamlanan değerlendirmeler OJS'in kendi kayıtlarından gösterilir; eklenti kurulmadan öncekiler de görünür. Hakem yanıt vermeden kaldırılan davetler ise OJS bunları sildiği için yalnız eklentinin kurulduğu (ya da 1.0.1.1'a yükseltildiği) andan itibaren kaydedilir; eklenti yalnız numara ve tarih saklar, ad ya da e-posta saklamaz. Kutuyu yalnız Hakem Ekle penceresini açabilen kullanıcılar görür; gönderinin yazarı hiçbir zaman görmez.

## Otomatik hatırlatmalar (varsayılan kapalı)

Her dergi için eklenti ayarlarından. Her değer gün cinsindendir, 0 kuralı kapatır:

| Kural | Ne zaman gider |
|---|---|
| Davet yanıtlanmadı: ilk / ikinci hatırlatma | davetten X / Y gün sonra |
| Yanıt son tarihinden kaç gün önce | yanıt son tarihine o kadar gün kaldığında |
| Davet kabul edildi ancak değerlendirme henüz gönderilmedi: ilk / ikinci hatırlatma | kabulden X / Y gün sonra |
| Değerlendirme son tarihinden kaç gün önce | son tarihe o kadar gün kaldığında (şablonda `{$daysRemaining}`) |

Güvenceler:
- Kurallar yalnızca otomatik hatırlatmalar açıldıktan sonra oluşturulan atamalara uygulanır (değiştirilebilir).
- Her kural bir atamaya en fazla bir kez gider.
- Son 24 saatte hakeme herhangi bir hatırlatma ulaştıysa (eklentiden ya da OJS'in kendi bağlantısından) hiçbir şey gönderilmez; süre ayarlanabilir.
- 3 günden fazla gecikmiş bir hatırlatma gönderilmez, atlanır.

Ayarlar sayfasında bu derginin son otomatik çalışması (zamanı ve sayıları), OJS'in kendi otomatik hakem hatırlatmaları da açıksa bir uyarı, sıradaki otomatik hatırlatmalar (bir sonraki çalışmada kimlere gideceği) ve son gönderilen hatırlatmalar görünür.

### Otomatik hatırlatmalar ne zaman çalışır?

- **Acron** (OJS'in yerleşik zamanlayıcı eklentisi, genellikle açık) günde bir kez çalıştırır. Kurulumdan sonra eklentiyi bir kez etkinleştirin ki Acron görevi tanısın.
- Acron kapalıysa, oturum açmış bir kullanıcının açtığı her yönetim sayfası en fazla saatte bir çalışma başlatır (yalnızca en az bir dergide otomatik hatırlatmalar açıksa).
- İsteğe bağlı gerçek cron: `php tools/runScheduledTasks.php plugins/generic/reviewerFollowUp/scheduledTasks.xml`

Çalışmalar üst üste binmez: eklenti bir kilit tutar; bir çalışma yarıda kalırsa kilit 15 dakika sonra kendiliğinden açılır.

## E-posta şablonları

`REVIEWER_FOLLOWUP_INVITE`, `REVIEWER_FOLLOWUP_REVIEW`, `REVIEWER_FOLLOWUP_DUE_SOON`, `REVIEWER_FOLLOWUP_RESPONSE_DUE`; Ayarlar → İş Akışı → E-postalar ekranından düzenlenir. Her hatırlatma eklentinin kendi şablonunu kullanır: davet hatırlatmaları `REVIEWER_FOLLOWUP_INVITE`, değerlendirme hatırlatmaları `REVIEWER_FOLLOWUP_REVIEW`, "son tarih yaklaşıyor" `REVIEWER_FOLLOWUP_DUE_SOON`, "yanıt son tarihi yaklaşıyor" `REVIEWER_FOLLOWUP_RESPONSE_DUE`.

**Dil:** OJS'in kendi e-posta formlarında olduğu gibi, elle gönderilen hatırlatma editörün arayüz dilinde hazırlanır; otomatik hatırlatmalar derginin birincil dilinde gider. Şablonun o dilde metni yoksa derginin birincil dili, o da yoksa İngilizce kullanılır.

Değişkenler: `{$reviewerName}`, `{$reviewerUserName}`, `{$submissionTitle}`, `{$submissionReviewUrl}`, `{$responseDueDate}`, `{$reviewDueDate}`, `{$daysRemaining}`, `{$passwordResetUrl}`, `{$contextName}`, `{$editorialContactSignature}`. Dergide tek tıkla hakem erişimi açıksa değerlendirme bağlantısı bir erişim anahtarı taşır (OJS'teki gibi).

## Kayıt

Her deneme (gönderildi, başarısız, atlandı) eklentinin kendi kaydına yazılır; gönderilen hatırlatmalar gönderinin Etkinlik Kaydı'nda da görünür. "Gönderildi", OJS e-posta sisteminin iletiyi kabul ettiği anlamına gelir; gelen kutusuna ulaştığı doğrulanamaz. Hatırlatma göndermek OJS'in hakem atama verisini değiştirmez; eklentinin orada yaptığı tek değişiklik, editörün hatırlatma penceresinde seçtiği yeni son tarihtir (yanıt ve değerlendirme son tarihi). Tabloları (`reviewer_followup_log`, `reviewer_followup_sent`, `reviewer_followup_removed`) eklenti devre dışı bırakıldığında ya da kaldırıldığında silinmez.

Eklentinin iç adı `reviewerFollowUp` olarak kalır (klasör, ayarlar, tablolar, şablon anahtarları).

## Diller

İngilizce, Türkçe, İspanyolca. Bunların dışındaki arayüz dillerinde eklentinin metinleri İngilizce görünür.

Değişiklikler: [CHANGELOG.md](CHANGELOG.md)

---

Developed by OJS Services — https://ojs-services.com · info@ojs-services.com
