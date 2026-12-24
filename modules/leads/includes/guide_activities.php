<?php
/**
 * guide_activities.php — cultural / local activities organised by the safari guide on the spot (Roberto, 14 Nov 2026):
 * no supplier booking, so no document expected in invoices/ and never a Booking follow-up line.
 * Shared by booking_check.php (bc_services() skips them) and the Booking follow-up (followup_classify.php
 * followup_guide_activity_only() drops / closes Claude-check findings about them). Pure, no dependencies, PHP-7 style.
 *
 * Town / city tour, lunch in town (Roberto, 20 Nov 2026: "lunch in town 20 pp", "town lunch", "lunch in Arusha town"),
 * Iraqw and Maasai bomas, Mto wa Mbu, Materuni, Lake Eyasi (Hadzabe, Datoga), Lake Natron, Napuro / Napuru (paid on the spot; Roberto, 22 Dec 2026), Lake Duluti (walk,
 * canoe), Shanga, coffee plantation / farm / tour (Roberto, 24 Nov 2026, VaniaLaRocca: "Shanga non si prenota e nemmeno
 * la visita del coffee plantation"; "coffee" alone is not enough — Arusha Coffee Lodge is a lodge). Matched anywhere in
 * the item ("Visit Iraqw boma", "Materuni waterfalls & coffee", "Shanga e poi vanno al Tarangire"); transfers are
 * excepted by the callers. Mara day trip (Roberto, 26 Nov 2026, GRP: "non c'è prenotazione, li porterà la nostra guida"):
 * a game drive with our own jeep and guide, nothing to book ("Mara (river) day trip" only — "Mara" alone may be a camp).
 * Kilimanjaro / Meru climb (Roberto, 22 Dec 2026: "Kili climbing", "Kilimanjaro Trekking", "Marangu trek 2 pax"): nothing
 * to book, like the camps on the route (BC_TREK_CAMP).
 */
const BC_GUIDE_ACTIVITY = '/\b(town tour|city tour|lunch in (\w+ )?town|town lunch|iraq[wk]|maa?sai|mto ?wa ?mbu|materuni|eyasi|hadza(be)?|datoga|natron|napur[ou]|duluti|shanga|coffee (plantation|farm|tour|estate)s?|mara (river )?day[ -]?trip|(kili(manjaro)?|meru|machame|marangu|lemosho|rongai|umbwe)( route)? (climb(ing)?|trek(king)?)|(climb(ing)?|trek(king)?) (of |to |the |on |mt\.? ?|mount )*(kili(manjaro)?|meru))\b/i';

/**
 * Camps and huts on the Kilimanjaro / Meru routes (Calc HOTEL text): not booked, no invoice or voucher (Roberto, 22 Dec 2026:
 * "i camp del trekking non si prenotano"). Only at the start of the text and with "camp" / "hut" where the name is also a
 * lodge's: Kibo Camp / Kibo Safari Camp (Amboseli), Kibo Palace, Marangu Hotel, Machame lodges are stays to book.
 */
const BC_TREK_CAMP = '/^\W*(?:(?:machame|shira(?:\s*(?:cave|plateau|[12]|one|two))?|karanga|mweka|umbwe(?:\s*cave)?|lemosho|rongai|mti\s*mkubwa|big\s*tree'
                   . '|moir|lava\s*tower|kikelewa|kikelelwa|mawenzi(?:\s*tarn)?|(?:first|second|third)\s*cave|millennium)\s*(?:camp(?:site)?|huts?)'
                   . '|(?:kibo|mandara|school|saddle)\s*huts?|barafu|barranco|horombo|miriakamba)\b/i';

/** Hotel text the client arranges himself ("Pemba own arrangement", "self arranged"): no supplier, no invoice to check. */
const BC_OWN_ARRANGEMENT = '/\b(own|self)[\s-]*arr/i';

/**
 * Same meaning, closing the text (24 Dec 2026, request 3613): "Turaco Ngorongoro Valley - Booked By Customer", "RIU Palace booked by agent".
 * Not "Serval booked by agent for La Sala" nor a cell with several hotels ("Pearl … 2 pax, MyBlue booked by agent"): only part of the
 * group arranges it, the rest is ours to book.
 */
const BC_BOOKED_BY_CLIENT = '/^[^,;+\/&]*\bbooked\s+by\s+(the\s+)?(customer|client|guest|agent|agency)s?\s*[)\].]*\s*$/i';

/** Does this Calc hotel text say the clients / agency book the hotel themselves? */
function bc_own_arrangement(string $hotel): bool {
    return preg_match(BC_OWN_ARRANGEMENT, $hotel) || preg_match(BC_BOOKED_BY_CLIENT, trim($hotel));
}
