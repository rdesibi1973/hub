/*
 * movement_extractor.js — Safari Calc (CONF / RECAP sheet) → arrival / departure / transfer rows.
 * Shared by the Movement extractor of modules/operations/index.php and modules/leads/index.php
 * (one copy: change it here only). No DOM: the pages render extRows themselves.
 *
 * Row: {type, date (dd/mm/yyyy), client, pax, flight, time, pickup, dropoff, driver, notes, dropbox,
 *       _note (kind of row), _info (grey hint), _warn (shown in red: check before saving)}.
 *
 * Main arrival / departure date (21 Dec 2026): the date written in the flight text ("22DEC", "22 DEC",
 * "22/12", "22/12/2026") of the line landing at / leaving from a safari airport, not the first / last
 * Calc day: a flight landing after midnight belongs to the next calendar day (the night shift of the
 * daily list then shows it on the evening before). No date in the text → Calc day + hint.
 */

const AIRPORTS=[[['JRO','KILI','KILIMANJARO'],'JRO Kilimanjaro Airport'],[['DAR DOMESTIC'],'Dar domestic airport'],[['DAR ES SALAAM','DAR INTL','DAR INTERNATIONAL'],'Dar international airport'],[['DAR'],'Dar international airport'],[['ZNZ','ZANZIBAR'],'Zanzibar airport'],[['PEMBA'],'Pemba airport'],[['MAFIA'],'Mafia airport'],[['ARK','ARUSHA AIRPORT'],'Arusha airport'],[['NAMANGA'],'Namanga border'],[['ISEBANIA','ISEBANI'],'Isebania border'],[['TAVETA'],'Taveta border']];
const TRANSFER_DEST=[[['ZNZ','ZANZIBAR'],'Zanzibar airport'],[['PEMBA'],'Pemba airport'],[['MAFIA'],'Mafia airport'],[['DAR'],'Dar international airport'],[['JRO','KILI','KILIMANJARO'],'JRO Kilimanjaro Airport']];
const ISLAND_DEST=['ZNZ','ZANZIBAR','PEMBA','MAFIA','DAR'];
const HOTEL_AIRPORT_MAP=[[['MVUVI','VILLA KIVA','DREAMS OF ZANZIBAR','PEARL','MYBLUE','RIU PALACE','RIU JAMBO','ROYAL ZANZIBAR','Z HOTEL','NUNGWI','ZURI','TEMBO','FORODHANI'],'Zanzibar airport'],[['MANTA','AYANA','PEMBA PARADISE','FUNDU LAGOON'],'Pemba airport'],[['POLEPOLE','POLE POLE','MAFIALODGE','MAFIA LODGE','KILELENI','BUTIAMA','SHAMBA KILOLE'],'Mafia airport'],[['SLIPWAY','SERENA DAR'],'Dar international airport']];
const SAFARI_IATA=['JRO','ZNZ','DAR','ARK','PMA','MYW','MWZ'];
const AIRSTRIP_NAMES={arusha:'Arusha airport',seronera:'Seronera airstrip',kogatende:'Kogatende airstrip'};
/** Night shift of the daily list (ops_service.php OPS_NIGHT_CUTOFF): 00:00–05:59 shows on the previous day. */
const MX_NIGHT_CUTOFF='06:00';
/** A flight-text date further than this from the Calc day is a typo, not the flight day. */
const MX_MAX_DATE_GAP=7;
const MX_MONTHS={JAN:1,FEB:2,MAR:3,APR:4,MAY:5,JUN:6,JUL:7,AUG:8,SEP:9,OCT:10,NOV:11,DEC:12,GEN:1,MAG:5,GIU:6,LUG:7,AGO:8,SET:9,OTT:10,DIC:12};
/**
 * IATA codes of the airlines in our Calcs (same list as ops_service.php OPS_AIRLINES): a code + number is a
 * flight only with one of these — "il 21/12" is not flight IL 21 (21 Dec 2026, row 1218).
 */
const MX_AIRLINES=['ET','TK','KQ','QR','EK','EY','FZ','G9','KL','AF','LH','LX','SN','OS','AZ','IB','BA','MS','WB','TC','PW','XY','J9','WY','GF','SV','RJ','MK','HM','UM','TM','KP','5H','DY','DE','X3','OR','NO','V7','W6','W4','EW','HV','LO','AI','6E','SQ','CX','DL','UA','AA','AC','VY','U2','FR','JE','PC','A3','TP','SK','AY','EI','UX','LY','B5','QZ','SA','FN','8Q','TB'];
/** Of those, the codes also read alone ("… 00:15 TK"), written in capitals: not words (OPS_AIRLINES_BARE). */
const MX_AIRLINES_BARE=['ET','TK','KQ','QR','EK','EY','FZ','KL','AF','LH','LX','SN','OS','AZ','IB','BA','WB','TC','PW','WY','GF','SV','MK','HM','TM','KP','V7','W6','W4','EW'];

function pad(n){return String(n).padStart(2,'0');}
function isNumeric(v){return v!==null&&v!==''&&v!==' '&&!isNaN(parseFloat(String(v)));}

function fmtDate(val){
  if(!val)return'';
  if(val instanceof Date)return pad(val.getDate())+'/'+pad(val.getMonth()+1)+'/'+val.getFullYear();
  const s=String(val).trim();
  if(/^\d{1,2}\/\d{1,2}\/\d{4}$/.test(s))return s;
  const mISO=s.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if(mISO)return mISO[3]+'/'+mISO[2]+'/'+mISO[1];
  const MO={jan:1,feb:2,mar:3,apr:4,may:5,jun:6,jul:7,aug:8,sep:9,oct:10,nov:11,dec:12,set:9,ott:10,mag:5,giu:6,lug:7,ago:8};
  const m=s.match(/(\d{1,2})[\s\/]([a-zA-Z]{3})[\s\/](\d{4})/);
  if(m){const mo=MO[m[2].toLowerCase()];if(mo)return pad(parseInt(m[1]))+'/'+pad(mo)+'/'+m[3];}
  const m3=s.match(/([A-Za-z]{3,9})\s+(\d{1,2}),?\s+(\d{4})$/);
  if(m3){const mo=MO[m3[1].toLowerCase().substring(0,3)];if(mo)return pad(parseInt(m3[2]))+'/'+pad(mo)+'/'+m3[3];}
  const m4=s.match(/^(\d{1,2})-([a-zA-Z]{3})-(\d{4})$/);
  if(m4){const mo=MO[m4[2].toLowerCase()];if(mo)return pad(parseInt(m4[1]))+'/'+pad(mo)+'/'+m4[3];}
  return s;
}

function extractTime(s){if(!s)return'';const m=String(s).match(/(\d{1,2})[.,:h](\d{2})\s*(am|pm)?/i);if(!m)return'';let h=parseInt(m[1]),mn=m[2];const ap=(m[3]||'').toLowerCase();if(ap==='pm'&&h<12)h+=12;if(ap==='am'&&h===12)h=0;return pad(h)+':'+mn;}
function extractFlight(s){if(!s)return'';s=String(s).trim();const m=s.match(/\b([A-Z]{2,3})\s*(\d{2,4})\b/);if(m)return m[1]+' '+m[2];const m2=s.match(/\bby\s+([A-Z]{2,3})\b/i);if(m2)return m2[1].toUpperCase();return'';}
function matchAirport(text){if(!text)return'';const up=String(text).toUpperCase();for(const[keys,name]of AIRPORTS)if(keys.some(k=>up.includes(k)))return name;return'';}
function matchAirportFromPark(park){if(!park)return'';const up=String(park).toUpperCase();if(up.includes('JRO')||up.includes('KILI'))return'JRO Kilimanjaro Airport';if(up.includes('ZNZ')||up.includes('ZANZIBAR'))return'Zanzibar airport';if(up.includes('PMA')||up.includes('PEMBA'))return'Pemba airport';if(up.includes('MAFIA'))return'Mafia airport';if(up.includes('DAR'))return'Dar international airport';if(up.includes('NAMANGA'))return'Namanga border';if(up.includes('ISEBANIA')||up.includes('ISEBANI'))return'Isebania border';if(up.includes('TAVETA'))return'Taveta border';return '';}
function detectTransferAirport(park){if(!park||!park.includes('-'))return'';const dest=park.toUpperCase().split('-').pop().trim();for(const[keys,name]of TRANSFER_DEST)if(keys.some(k=>dest.includes(k)))return name;return'';}
function detectExplicitDepartureAirport(park){if(!park)return'';const parts=park.toUpperCase().split('-').map(s=>s.trim());if(parts.length!==3)return'';const mid=parts[1];for(const[keys,name]of AIRPORTS)if(keys.some(k=>mid.includes(k)))return name;return'';}
function detectAirportFromHotel(h){if(!h)return'';const up=String(h).toUpperCase();for(const[keys,airport]of HOTEL_AIRPORT_MAP)if(keys.some(k=>up.includes(k)))return airport;return'';}
function detectDriverFromHotel(h){return getDriverByDropoff(detectAirportFromHotel(h));}
function getIslandDriver(park){const up=String(park||'').toUpperCase();const dest=up.includes('-')?up.split('-').pop().trim():up;if(dest.includes('ZNZ')||dest.includes('ZANZIBAR')||dest.includes('PEMBA'))return'Iddi';if(dest.includes('DAR'))return'Majid';if(dest.includes('MAFIA'))return'operated by the lodge';return'';}
function getDriverByDropoff(d){const up=String(d||'').toUpperCase();if(up.includes('ZANZIBAR')||up.includes('ZNZ')||up.includes('PEMBA'))return'Iddi';if(up.includes('DAR'))return'Majid';if(up.includes('MAFIA'))return'operated by the lodge';return'';}
function isIslandDest(park){if(!park||!park.includes('-'))return false;const dest=park.toUpperCase().split('-').pop().trim();return ISLAND_DEST.some(k=>dest.includes(k));}
function detectIslandOriginAirport(park){if(!park||!park.includes('-'))return'';const parts=park.toUpperCase().split('-');const dest=parts[parts.length-1].trim();const origin=parts[0].trim();if(ISLAND_DEST.some(k=>dest.includes(k)))return'';for(const[keys,name]of TRANSFER_DEST)if(keys.some(k=>origin.includes(k)))return name;return'';}
function getArrivalAirportForDest(d){const up=String(d||'').toUpperCase();for(const[keys,name]of AIRPORTS)if(keys.some(k=>up.includes(k)))return name;const region=getDepartureAirstrip(up);return(region&&AIRSTRIP_NAMES[region])||'';}
function getDepartureAirstrip(h){const up=String(h||'').toUpperCase();if(up.includes('KOGATENDE')||up.includes('NORTH SEREN')||up.includes('LAMAI')||up.includes('MARA')||up.includes('KOGATEN')||up==='KGD')return'kogatende';if(up.includes('SERONERA')||up.includes('SERENGETI')||up==='SEU')return'seronera';if(up.includes('ARUSHA')||up.includes('KARATU')||up.includes('TARANGIRE')||up.includes('MANYARA')||up.includes('MONDULI')||up.includes('NGORONGORO')||up.includes('MARERA')||up.includes('EXPLORERS LODGE'))return'arusha';return'';}
function getIslandDepartureAirport(hotelName,parkName,fallbackText){const region=getDepartureAirstrip(hotelName)||getDepartureAirstrip(parkName);if(region&&AIRSTRIP_NAMES[region])return AIRSTRIP_NAMES[region];return matchAirport(fallbackText)||'Arusha airport';}
function cleanHotelName(name){if(!name)return name;return name.replace(/\s+booked\s+by\s+.*/i,'').replace(/\s+in\s+(all\s+inclusive|bb|hb|fb|ai)\s*$/i,'').replace(/[\s-]+(all\s+inclusive|bb|hb|fb|ai)\s*$/i,'').replace(/\s+(deluxe\s+room|deluxe|sea\s*view|garden\s*view|superior\s+r[oa]{1,2}m|superior)\s*$/i,'').trim();}
function extractClientName(filename){const base=filename.replace(/\.xlsx?$/i,'').split('/').pop().split('\\').pop();const parts=base.split('_').filter(Boolean);for(const part of parts){if(/^\d+$/.test(part))continue;const split=part.replace(/([a-z])([A-Z])/g,'$1 $2');if(split.includes(' '))return split.replace(/\s*\(.*?\)\s*/g,'').trim();}const raw=parts.find(p=>!/^\d+$/.test(p))||'';return raw.replace(/\s*\(.*?\)\s*/g,'').trim();}
function newRow(o){return Object.assign({type:'Arrival',date:'',client:'',pax:'',flight:'',time:'',pickup:'',dropoff:'',driver:'',notes:'',dropbox:'',_note:'',_info:'',_warn:''},o);}
function parseExtDate(s){if(!s)return 0;const m=s.match(/(\d{1,2})\/(\d{1,2})\/(\d{4})/);return m?new Date(+m[3],+m[2]-1,+m[1]).getTime():0;}
function parseIataLine(line){if(!line)return null;const s=String(line).replace(/\xa0/g,' ').trim().replace(/^\d+\.\s*/,'');const m=s.match(/^(?:\d+\.?\s+)?([A-Z0-9]{2,3})\s+(\d{2,4})(?:\s+[A-Z])?\s+\d{2}[A-Z]{3}(?:\s+\d)?\s+([A-Z]{6})(?:\s+[A-Z0-9]+){0,3}\s+(\d{4})\s+#?(\d{4})/i);if(!m)return null;const route=m[3].toUpperCase();return{flight:m[1].toUpperCase()+' '+m[2],origin:route.substring(0,3),dest:route.substring(3,6),depTime:m[4],arrTime:m[5]};}
function iataTimeToHHMM(t){return pad(parseInt(t.substring(0,2)))+':'+t.substring(2,4);}

// ── Dates in the flight text ────────────────────────────────────────────────

/** dd/mm/yyyy → yyyy-mm-dd ('' if not a date). */
function mxIso(dmy){const m=String(dmy||'').match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);return m?m[3]+'-'+pad(m[2])+'-'+pad(m[1]):'';}
function mxDmy(iso){const m=String(iso||'').match(/^(\d{4})-(\d{2})-(\d{2})$/);return m?m[3]+'/'+m[2]+'/'+m[1]:'';}
function mxShort(iso){const m=String(iso||'').match(/^\d{4}-(\d{2})-(\d{2})$/);return m?m[2]+'/'+m[1]:'';}
function mxAddDays(iso,n){const d=new Date(iso+'T12:00:00Z');d.setUTCDate(d.getUTCDate()+n);return d.toISOString().substring(0,10);}
function mxDayDiff(a,b){return Math.round((Date.parse(a+'T12:00:00Z')-Date.parse(b+'T12:00:00Z'))/86400000);}
/** Day + month (+ year when written) → ISO; no year = the year that puts it closest to $refIso (Dec → Jan). */
function mxMakeDate(d,mo,y,refIso){
  const valid=(yy)=>{const t=new Date(Date.UTC(yy,mo-1,d));return t.getUTCMonth()===mo-1&&t.getUTCDate()===d;};
  if(mo<1||mo>12||d<1||d>31)return'';
  if(y){if(y<100)y+=2000;return valid(y)?y+'-'+pad(mo)+'-'+pad(d):'';}
  const ry=parseInt(String(refIso||'').substring(0,4))||new Date().getFullYear();
  let best='';
  for(const yy of[ry-1,ry,ry+1]){if(!valid(yy))continue;const iso=yy+'-'+pad(mo)+'-'+pad(d);if(!best||!refIso||Math.abs(mxDayDiff(iso,refIso))<Math.abs(mxDayDiff(best,refIso)))best=iso;}
  return best;
}
/** First date written in a line: "22DEC", "22 DEC", "22 DIC", "22/12", "22/12/2026", "22.12.2026" → ISO, else ''. */
function mxLineDate(line,refIso){
  const up=String(line||'').replace(/\xa0/g,' ').toUpperCase();
  const found=[];
  const reMon=/\b(\d{1,2})\s?(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC|GEN|MAG|GIU|LUG|AGO|SET|OTT|DIC)\b/g;
  let m;
  while((m=reMon.exec(up))){const iso=mxMakeDate(+m[1],MX_MONTHS[m[2]],0,refIso);if(iso)found.push([m.index,iso]);}
  const reNum=/(?:^|[^\d\/:.])(\d{1,2})\/(\d{1,2})(?:\/(\d{4}|\d{2}))?(?![\d\/])/g;
  while((m=reNum.exec(up))){const iso=mxMakeDate(+m[1],+m[2],m[3]?+m[3]:0,refIso);if(iso)found.push([m.index,iso]);}
  const reDot=/(?:^|[^\d\/:.])(\d{1,2})\.(\d{1,2})\.(20\d{2})(?!\d)/g;   // "20.09.2027" (with its year only: "20.09" is a time)
  while((m=reDot.exec(up))){const iso=mxMakeDate(+m[1],+m[2],+m[3],refIso);if(iso)found.push([m.index,iso]);}
  found.sort((a,b)=>a[0]-b[0]);
  return found.length?found[0][1]:'';
}

// ── One flight line ─────────────────────────────────────────────────────────

/** Route of a line: GDS "ADDJRO", "ADD-JRO", "IST - JRO", "ADD/JRO" → {origin, dest}, else null. */
function mxRoute(line){
  const g=parseIataLine(line);if(g)return{origin:g.origin,dest:g.dest};
  const up=String(line||'').replace(/\xa0/g,' ').toUpperCase();
  let m=up.match(/\b([A-Z]{3})\s?[-–\/>]\s?([A-Z]{3})\b/);
  if(m)return{origin:m[1],dest:m[2]};
  // Glued "ADDJRO" outside a GDS line only next to a safari airport ("FLAVIO" is no route).
  const re=/\b([A-Z]{3})([A-Z]{3})\b/g;
  while((m=re.exec(up)))if(SAFARI_IATA.includes(m[1])||SAFARI_IATA.includes(m[2]))return{origin:m[1],dest:m[2]};
  return null;
}
function mxFlightIn(text){
  const up=text.toUpperCase();
  const re=/\b([A-Z]{2}|[A-Z]\d|\d[A-Z])\s?(\d{2,4})\b(?![:.,\/H]\d)/g;let m;
  while((m=re.exec(up)))if(MX_AIRLINES.includes(m[1]))return m[1]+' '+m[2];
  m=up.match(/\b([A-Z]{2}|[A-Z]\d|\d[A-Z])\s+[A-Z]{3}\s?[-–\/>]\s?[A-Z]{3}\b/);
  if(m&&MX_AIRLINES.includes(m[1]))return m[1];
  m=up.match(/\bBY\s+([A-Z]{2}|[A-Z]\d|\d[A-Z])\b/);
  if(m&&MX_AIRLINES.includes(m[1]))return m[1];
  m=text.match(new RegExp('(?:^|[^A-Za-z0-9])('+MX_AIRLINES_BARE.join('|')+')(?![A-Za-z0-9])(?!\\s{0,2}\\d)'));
  return m?m[1]:'';
}
/**
 * Flight of a line: "ET815", "ET 815" (known airline code), "TK IST-JRO" (airline before the route), "by TK",
 * "… 00:15 TK". Text in parentheses ("(IST-JRO, da MXP il 21/12)") only when the rest has no flight.
 */
function mxFlight(line){
  const g=parseIataLine(line);if(g)return g.flight;
  const s=String(line||'').replace(/\xa0/g,' ');
  return mxFlightIn(s.replace(/\([^)]*\)/g,' '))||mxFlightIn(s);
}
/** Times of a line, in order ("08:20-10:40", "8.20", "1305 1440" in a GDS line). */
function mxTimes(line){
  const g=parseIataLine(line);if(g)return[iataTimeToHHMM(g.depTime),iataTimeToHHMM(g.arrTime)];
  // Full dates out first ("20.09.2027" is not 20:09); "PM", "P.M." (same rules as includes/flight_times.php).
  const s=String(line||'').replace(/\xa0/g,' ').replace(/(^|[^\d.:\/])\d{1,2}([.\/-])\d{1,2}\2(?:20\d{2}|\d{2})(?![.:\/]?\d)/g,'$1 ');
  const out=[];const re=/(\d{1,2})[.,:h](\d{2})(?:\s*([ap])\.?m\b)?/gi;let m;
  while((m=re.exec(s))){let h=parseInt(m[1]);const ap=(m[3]||'').toLowerCase();if(ap==='p'&&h<12)h+=12;if(ap==='a'&&h===12)h=0;if(h<24&&+m[2]<60)out.push(pad(h)+':'+m[2]);}
  return out;
}
function mxLeg(line,refIso){return{line:String(line||''),route:mxRoute(line),flight:mxFlight(line),times:mxTimes(line),date:mxLineDate(line,refIso)};}
/** A line holds a flight: a time plus a flight number, a route or a date (a label like "(extra notte 21/12)" does not). */
function mxHasFlight(line){const l=mxLeg(line,'');return l.times.length>0&&!!(l.flight||l.route||l.date);}

/**
 * Flight, time, airport and date of one group's ARRIVAL / DEPARTURE lines.
 * kind 'arr': the (last) line landing at a safari airport, its arrival time = last time of the line,
 * +1 day when it is earlier than the departure time (overnight leg). kind 'dep': the first line
 * leaving from a safari airport, its first time. No such line: the first line with flight data.
 */
function mxResolve(lines,kind,refIso){
  const legs=lines.map(l=>mxLeg(l,refIso));
  let leg=null;
  if(kind==='arr'){for(const l of legs)if(l.route&&SAFARI_IATA.includes(l.route.dest))leg=l;}
  else leg=legs.find(l=>l.route&&SAFARI_IATA.includes(l.route.origin))||null;
  const atSafari=!!leg;
  if(!leg)leg=legs.find(l=>l.times.length||l.flight)||legs[0]||null;
  if(!leg)return{flight:'',time:'',airport:'',date:'',dateGuess:false,line:''};
  let time='';
  if(leg.times.length)time=(kind==='arr'&&atSafari&&leg.times.length>1)?leg.times[leg.times.length-1]:leg.times[0];
  let date=leg.date,dateGuess=false;
  if(date&&kind==='arr'&&atSafari&&leg.times.length>1&&leg.times[leg.times.length-1]<leg.times[0])date=mxAddDays(date,1);
  if(!date){
    // The date on a line of its own ("22 DEC" above "ET815 ADD-JRO 10:40"): only when the group has one.
    const ds=[...new Set(legs.filter(l=>l.date&&(l.times.length||l.flight||l.route)).map(l=>l.date))];
    if(ds.length===1){date=ds[0];dateGuess=true;}
  }
  let airport='';
  if(atSafari)airport=matchAirport(kind==='arr'?leg.route.dest:leg.route.origin)||'';
  if(!airport)airport=matchAirport(leg.line)||'';
  return{flight:leg.flight||extractFlight(leg.line),time,airport,date,dateGuess,line:leg.line.replace(/\xa0/g,' ').trim()};
}
// Old names, kept for any caller.
function resolveArrivalFlight(lines){const r=mxResolve(lines,'arr','');return{flight:r.flight,time:r.time,airport:r.airport};}
function resolveDepartureFlight(lines){const r=mxResolve(lines,'dep','');return{flight:r.flight,time:r.time,airport:r.airport};}

/**
 * "N pax" blocks of ARRIVAL / DEPARTURE DETAILS: {pax, name, label, flightLines}. The name is the text
 * before "N pax"; a flight written on the label line itself ("Flavio Marioni 1 pax: 29DEC TK JRO-IST 01:15")
 * is that group's flight line. Each group keeps its own lines only.
 */
function parseFlightSubGroups(lines){
  const groups=[];let cur=null;
  for(const line of lines){
    const s=String(line).replace(/\xa0/g,' ').trim();
    const m=s.match(/^(.*?)\b(\d+)\s*pax\b[\s:.,;\-–]*(.*)$/i);
    if(m){
      let name=m[1].replace(/[\s:,;\-–(]+$/,'').trim();const rest=(m[3]||'').trim();
      cur={pax:m[2],name,label:rest,flightLines:[]};
      if(rest&&mxHasFlight(rest)){cur.flightLines.push(rest);cur.label='';}
      else if(name&&mxHasFlight(name)){cur.flightLines.push(name);cur.name='';}
      groups.push(cur);
    }else if(cur)cur.flightLines.push(line);
  }
  return groups;
}

/** ARRIVAL / DEPARTURE DETAILS lines (column A) of a sheet, from row $from. */
function mxDetailLines(data,from){
  const arr=[],dep=[];let inArr=false,inDep=false;
  for(let i=from||0;i<data.length;i++){const r=data[i];if(!r)continue;const cell=String(r[0]||'').toUpperCase().trim();if(cell.includes('ARRIVAL')&&cell.includes('DETAIL')){inArr=true;inDep=false;continue;}if(cell.includes('DEPARTURE')&&cell.includes('DETAIL')){inDep=true;inArr=false;continue;}const v=r[0]&&String(r[0]).trim();if(!v)continue;if(inArr)arr.push(v);if(inDep)dep.push(v);}
  return{arr,dep};
}
function mxNorm(s){return String(s||'').toUpperCase().replace(/[^A-Z0-9]+/g,' ').trim();}
/** Words of a client name that identify its tab ("Fabrizio Florio" → FABRIZIO, FLORIO). */
function mxNameWords(name){return mxNorm(name).split(' ').filter(w=>w.length>=3&&!/^\d/.test(w)&&w!=='PAX');}

/**
 * Flight lines of a sub-group that has none in RECAP (21 Dec 2026, GRP2212: Florio's departure is only on
 * his tab "2PAX Fabrizio Florio"): the ARRIVAL / DEPARTURE DETAILS of the tab whose name holds every word
 * of the client name — that client's own block when the tab has several. Never another group's lines.
 * tabs: [{name, rows: array | () => array}] (mxWorkbookTabs()). → {tab, lines} or null.
 */
function mxOwnTabLines(tabs,name,kind){
  const words=mxNameWords(name);
  if(!words.length||!tabs||!tabs.length)return null;
  for(const t of tabs){
    const tn=' '+mxNorm(t.name)+' ';
    if(!words.every(w=>tn.includes(w)))continue;
    const rows=typeof t.rows==='function'?t.rows():t.rows;
    const d=mxDetailLines(rows||[],0);const lines=kind==='arr'?d.arr:d.dep;
    if(!lines.length)continue;
    const sgs=parseFlightSubGroups(lines);
    if(sgs.length>1){const own=sgs.find(s=>words.every(w=>mxNorm(s.name).includes(w)));if(own&&own.flightLines.length)return{tab:t.name,lines:own.flightLines};continue;}
    const ls=sgs.length===1?sgs[0].flightLines:lines;
    if(ls.length)return{tab:t.name,lines:ls};
  }
  return null;
}

/** The workbook's other visible tabs, each read only when asked: [{name, rows()}]. Needs SheetJS (XLSX). */
function mxWorkbookTabs(wb,skipName){
  const meta=(wb.Workbook&&wb.Workbook.Sheets)||[];
  return wb.SheetNames.filter((n,i)=>n!==skipName&&!(meta[i]&&meta[i].Hidden)).map(n=>{let c=null;return{name:n,rows:()=>c||(c=XLSX.utils.sheet_to_json(wb.Sheets[n],{header:1,defval:null,raw:false}))};});
}

/**
 * One "N pax" sub-group's flight: its own RECAP lines, else its own tab, else none (row with no time and
 * "flight missing in Calc"). → {info, lines, src}.
 */
function mxSubGroupFlight(sg,kind,refIso,tabs){
  let lines=sg.flightLines,src='';
  if(!lines.length){const own=mxOwnTabLines(tabs,sg.name,kind);if(own){lines=own.lines;src='flight from tab "'+own.tab+'"';}}
  return{info:mxResolve(lines,kind,refIso),lines,src};
}

/**
 * Date of a main arrival / departure: the flight-text date when there is one (kept when it differs
 * from the Calc day, with a visible note), else the Calc day with a hint.
 */
function mxMainDate(info,calcDmy,kind){
  const calcIso=mxIso(calcDmy);
  const what=kind==='arr'?'arrival':'departure',calcWhat=kind==='arr'?'first':'last';
  const out={date:calcDmy,info:'',warn:''};
  if(!info.date||!calcIso){out.info='date from Calc day, not from flight';}
  else{
    const gap=mxDayDiff(info.date,calcIso);
    if(Math.abs(gap)>MX_MAX_DATE_GAP)out.warn='flight text date '+mxShort(info.date)+' is '+Math.abs(gap)+' days from the '+calcWhat+' Calc day '+mxShort(calcIso)+': Calc day kept, check the date';
    else{
      out.date=mxDmy(info.date);
      if(gap!==0)out.warn=what+' '+mxShort(info.date)+(info.time?' '+info.time:'')+', '+calcWhat+' Calc day '+mxShort(calcIso);
      if(info.dateGuess)out.info='date from a flight-text line without an airport';
    }
  }
  if(info.time&&info.time<MX_NIGHT_CUTOFF){
    const iso=mxIso(out.date);
    if(iso)out.info=(out.info?out.info+' · ':'')+'night movement: on the '+mxShort(mxAddDays(iso,-1))+' daily list';
  }
  return out;
}

/**
 * opts.tabs: the workbook's other tabs (mxWorkbookTabs()), read for a sub-group with no flight line in RECAP.
 * Main rows also carry _calc (the Calc flight line) and _flightDate (its date, yyyy-mm-dd) for the
 * night confirmation (night_confirm.js).
 */
function extractMovements(data,clientName,dropboxFile,opts){
  const tabs=(opts&&opts.tabs)||[];
  let headerIdx=-1;
  for(let i=0;i<data.length;i++){const r=data[i];if(r&&r.some(c=>String(c||'').toUpperCase().trim()==='DATE')&&r.some(c=>String(c||'').toUpperCase().includes('PARK'))){headerIdx=i;break;}}
  if(headerIdx<0)return[];
  const hdr=data[headerIdx].map(c=>String(c||'').toUpperCase().trim());
  const ci=kw=>hdr.findIndex(h=>h.includes(kw));
  const colDate=ci('DATE'),colPark=ci('PARK'),colFlights=ci('FLIGHT'),colHotel=ci('HOTEL'),colAct=ci('ACTIVIT');
  const colActDesc=hdr.findIndex((h,i)=>h.includes('ACTIVIT')&&i>colAct);
  let totalPax='';
  for(let i=0;i<headerIdx;i++){const r=data[i];if(r&&String(r[0]||'').toUpperCase().includes('TOT PAX')){totalPax=String(r[1]||'');break;}}
  let guide='';
  for(let i=headerIdx;i<data.length;i++){const r=data[i];if(!r)continue;if(String(r[0]||'').toUpperCase().startsWith('GUIDE')&&r[1]){const raw=String(r[1]).trim();const first=raw.split(/\s+/)[0];guide=first.charAt(0).toUpperCase()+first.slice(1).toLowerCase();break;}}
  const dataRows=[];
  for(let i=headerIdx+1;i<data.length;i++){const r=data[i];if(!r)continue;const dv=r[colDate];if(!dv)continue;if(String(r[0]||'').toUpperCase().includes('TOTAL'))break;const dateStr=fmtDate(dv);if(!dateStr)continue;dataRows.push({date:dateStr,park:String(r[colPark]||'').trim(),flights:String(r[colFlights]||'').trim(),actCost:r[colAct],actDesc:String(r[colActDesc]||'').trim(),hotel:String(r[colHotel]||'').trim()});}
  if(!dataRows.length)return[];
  while(dataRows.length>1&&!dataRows[dataRows.length-1].park)dataRows.pop();
  if(!dataRows.length)return[];
  const det=mxDetailLines(data,headerIdx);const arrLines=det.arr,depLines=det.dep;
  const depDetail=depLines[0]||'';
  const firstHotel=cleanHotelName(dataRows.find(r=>r.hotel&&r.hotel.trim()&&r.hotel.trim()!==' ')?.hotel.trim()||'');
  const base={client:clientName,pax:totalPax,driver:guide,dropbox:dropboxFile};
  const movements=[];
  const firstDay=dataRows[0].date,firstIso=mxIso(firstDay);
  const arrSubGroups=parseFlightSubGroups(arrLines);
  const arrFallbackPickup=arrLines.map(l=>matchAirport(l)).find(Boolean)||matchAirportFromPark(dataRows[0].park)||'JRO Kilimanjaro Airport';
  if(arrSubGroups.length>1){
    for(const sg of arrSubGroups){
      const{info,lines,src}=mxSubGroupFlight(sg,'arr',firstIso,tabs);
      const d=mxMainDate(info,firstDay,'arr');
      const pickup=info.airport||lines.map(l=>matchAirport(l)).find(Boolean)||arrFallbackPickup;
      const notes=[sg.name,sg.label].filter(Boolean).join(' ');
      movements.push(newRow({...base,type:'Arrival',date:d.date,pax:sg.pax,flight:info.flight,time:info.time,pickup,dropoff:firstHotel,notes,_note:'Main arrival (sub-group)',_info:[src,d.info].filter(Boolean).join(' · '),_warn:[lines.length?'':'flight missing in Calc',d.warn].filter(Boolean).join(' · '),_calc:info.line,_flightDate:info.date}));
    }
  }else{
    const arrInfo=mxResolve(arrLines,'arr',firstIso);
    const d=mxMainDate(arrInfo,firstDay,'arr');
    movements.push(newRow({...base,type:'Arrival',date:d.date,flight:arrInfo.flight,time:arrInfo.time,pickup:arrInfo.airport||arrFallbackPickup,dropoff:firstHotel,_note:'Main arrival',_info:d.info,_warn:d.warn,_calc:arrInfo.line,_flightDate:arrInfo.date}));
  }
  for(let i=0;i<dataRows.length-1;i++){
    const row=dataRows[i];
    const _sp=row.park.toUpperCase().split('-').map(s=>s.trim()).filter(Boolean);
    if(_sp.length===3&&(_sp[1].includes('ARK')||_sp[1].includes('ARUSHA'))&&(_sp[2].includes('JRO')||_sp[2].includes('KILI')||_sp[2].includes('KILIMANJARO'))){
      const _prevHotel=cleanHotelName(i>0?dataRows[i-1].hotel.trim():'');
      const _flightCode=extractFlight(row.flights);const _region=getDepartureAirstrip(_prevHotel);const _airstrip=(_region&&AIRSTRIP_NAMES[_region])||'Kogatende airstrip';
      movements.push(newRow({...base,type:'Departure',date:row.date,flight:_flightCode,time:'',pickup:_prevHotel,dropoff:_airstrip,driver:guide,_note:'Transfer: '+row.park}));
      movements.push(newRow({...base,type:'Departure',date:row.date,flight:'road transfer',time:'',pickup:'Arusha airport',dropoff:'JRO Kilimanjaro Airport',driver:guide,notes:'Road transfer ARK → JRO',_note:'Road transfer ARK → JRO'}));
      continue;
    }
    const transferAirport=detectTransferAirport(row.park);
    const islandOriginAirport=row.flights.trim()?detectIslandOriginAirport(row.park):'';
    if(!transferAirport&&!islandOriginAirport)continue;
    const flightCode=extractFlight(row.flights);
    const prevHotel=cleanHotelName(i>0?dataRows[i-1].hotel.trim():'');
    let dropoffAirport=transferAirport||islandOriginAirport;
    if(isIslandDest(row.park))dropoffAirport=getIslandDepartureAirport(prevHotel,i>0?dataRows[i-1].park:'',row.flights);
    const depDriver=getDriverByDropoff(dropoffAirport)||guide;
    movements.push(newRow({...base,type:'Departure',date:row.date,flight:flightCode,time:'',pickup:prevHotel,dropoff:dropoffAirport,driver:depDriver,_note:'Transfer: '+row.park}));
    if(isIslandDest(row.park)||(isNumeric(row.actCost)&&row.actDesc.toLowerCase().includes('transfer'))){
      const arrivalHotel=cleanHotelName(row.hotel.trim());
      const islandDriver=detectDriverFromHotel(arrivalHotel)||(isIslandDest(row.park)?getIslandDriver(row.park):'');
      let arrPickup;
      if(islandOriginAirport&&!transferAirport){const destPart=row.park.toUpperCase().split('-').pop().trim();arrPickup=getArrivalAirportForDest(destPart)||'';}
      else arrPickup=transferAirport;
      movements.push(newRow({...base,type:'Arrival',date:row.date,flight:flightCode,time:'',pickup:arrPickup,dropoff:arrivalHotel,driver:islandDriver||guide,_note:'Transfer arrival: '+row.park}));
    }
  }
  const lastRow=dataRows[dataRows.length-1];
  const lastIso=mxIso(lastRow.date);
  const rowsExcludingLast=dataRows.slice(0,-1);
  const lastTransferArr=[...movements].reverse().find(m=>m.type==='Arrival'&&m._note&&m._note.startsWith('Transfer arrival'));
  const transferDropoff=lastTransferArr?.dropoff||'';
  const lastNightHotel=cleanHotelName(([...rowsExcludingLast].reverse().find(r=>r.hotel&&r.hotel.trim()&&r.hotel.trim()!==' ')?.hotel.trim())||transferDropoff||lastRow.hotel.trim()||'');
  const lastNightRow=[...rowsExcludingLast].reverse().find(r=>r.hotel&&r.hotel.trim()&&r.hotel.trim()!==' ')||lastRow;
  let mainDropoff,islandMainDep=false;
  const hotelUp=String(lastNightHotel).toUpperCase();
  const hotelAirport=detectAirportFromHotel(lastNightHotel);
  if(hotelAirport)mainDropoff=hotelAirport;
  else if(hotelUp.includes('ZANZIBAR')||hotelUp.includes('ZNZ'))mainDropoff='Zanzibar airport';
  else if(hotelUp.includes('PEMBA'))mainDropoff='Pemba airport';
  else if(hotelUp.includes('MAFIA'))mainDropoff='Mafia airport';
  else if(hotelUp.includes('DAR ES SALAAM')||hotelUp.includes('DAR INTL')||hotelUp.includes('DAR DOMESTIC'))mainDropoff='Dar international airport';
  else{
    const explicitMainDep=detectExplicitDepartureAirport(lastRow.park);
    const depDestUp=depDetail.toUpperCase();
    const isIslandDep=ISLAND_DEST.some(k=>depDestUp.includes(k))||isIslandDest(lastRow.park);
    if(explicitMainDep){const _pp=lastRow.park.toUpperCase().split('-').map(s=>s.trim()).filter(Boolean);const _isArkJroMain=_pp.length===3&&(_pp[1].includes('ARK')||_pp[1].includes('ARUSHA'))&&(_pp[2].includes('JRO')||_pp[2].includes('KILI')||_pp[2].includes('KILIMANJARO'));if(_isArkJroMain){const _r=getDepartureAirstrip(lastNightHotel)||getDepartureAirstrip(lastNightRow.park);mainDropoff=(_r&&AIRSTRIP_NAMES[_r])||'Kogatende airstrip';}else mainDropoff=explicitMainDep;}
    else if(isIslandDep){const _ppI=lastRow.park.toUpperCase().split('-').map(s=>s.trim()).filter(Boolean);const _seg2=_ppI.length>=3?_ppI[1]:'';const _arstripRgn=_seg2?getDepartureAirstrip(_seg2):'';if(_arstripRgn&&AIRSTRIP_NAMES[_arstripRgn])mainDropoff=AIRSTRIP_NAMES[_arstripRgn];else mainDropoff=detectTransferAirport(lastRow.park)||matchAirport(depDetail)||'Zanzibar airport';islandMainDep=true;}
    else mainDropoff=matchAirportFromPark(lastRow.park)||matchAirport(depDetail)||'JRO Kilimanjaro Airport';
  }
  const depSubGroups=parseFlightSubGroups(depLines);
  const mainDepDriver=getDriverByDropoff(mainDropoff)||guide;
  let mainDepInfo=null,mainDepDate=lastRow.date;
  if(depSubGroups.length>1){
    for(const sg of depSubGroups){
      const{info,lines,src}=mxSubGroupFlight(sg,'dep',lastIso,tabs);
      const d=mxMainDate(info,lastRow.date,'dep');
      const notes=[sg.name,sg.label].filter(Boolean).join(' ');
      movements.push(newRow({...base,type:'Departure',date:d.date,pax:sg.pax,flight:info.flight,time:info.time,pickup:lastNightHotel,dropoff:mainDropoff,driver:mainDepDriver,notes,_note:'Main departure (sub-group)',_info:[src,d.info].filter(Boolean).join(' · '),_warn:[lines.length?'':'flight missing in Calc',d.warn].filter(Boolean).join(' · '),_calc:info.line,_flightDate:info.date}));
    }
  }else{
    mainDepInfo=mxResolve(depLines,'dep',lastIso);
    const d=mxMainDate(mainDepInfo,lastRow.date,'dep');mainDepDate=d.date;
    movements.push(newRow({...base,type:'Departure',date:d.date,flight:mainDepInfo.flight,time:mainDepInfo.time,pickup:lastNightHotel,dropoff:mainDropoff,driver:mainDepDriver,_note:'Main departure',_info:d.info,_warn:d.warn,_calc:mainDepInfo.line,_flightDate:mainDepInfo.date}));
  }
  const _parkParts=lastRow.park.toUpperCase().split('-').map(s=>s.trim()).filter(Boolean);
  if(_parkParts.length===3){const _mid=_parkParts[1];const _end=_parkParts[2];if((_mid.includes('ARK')||_mid.includes('ARUSHA'))&&(_end.includes('JRO')||_end.includes('KILI')||_end.includes('KILIMANJARO'))){movements.push(newRow({...base,type:'Departure',date:lastRow.date,flight:'road transfer',time:'',pickup:'Arusha airport',dropoff:'JRO Kilimanjaro Airport',driver:guide,notes:'Road transfer ARK → JRO',_note:'Road transfer ARK → JRO'}));}}
  if(islandMainDep&&depSubGroups.length<=1){const _islandHotel=cleanHotelName(lastRow.hotel&&lastRow.hotel.trim()?lastRow.hotel.trim():'');if(_islandHotel){const _islandArrDriver=getDriverByDropoff(mainDropoff)||getIslandDriver(lastRow.park)||guide;movements.push(newRow({...base,type:'Arrival',date:mainDepDate,flight:mainDepInfo?mainDepInfo.flight:'',time:'',pickup:mainDropoff,dropoff:_islandHotel,driver:_islandArrDriver,_note:'Island arrival: '+mainDropoff+' → hotel'}));}}
  movements.sort((a,b)=>{const da=parseExtDate(a.date),db=parseExtDate(b.date);if(da!==db)return da-db;if(a.type==='Arrival'&&b.type==='Departure')return -1;if(a.type==='Departure'&&b.type==='Arrival')return 1;return 0;});
  return movements;
}

/** Hint / warning line under a row label in the extractor preview (HTML). */
function mxRowFlags(r){
  const esc=s=>String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  let h='';
  if(r._warn)h+='<span class="row-note" style="color:#b42318;font-weight:700">⚠ '+esc(r._warn)+'</span>';
  if(r._info)h+='<span class="row-note" style="font-style:italic">'+esc(r._info)+'</span>';
  return h;
}
