//! Canonical Masto entity presentation helpers, kept separate from authority.
use super::*;
pub(super) fn encode(raw:&str)->String{let mut out=String::new();for b in raw.bytes(){if b.is_ascii_alphanumeric()||b"-_.~".contains(&b){out.push(b as char)}else{out.push_str(&format!("%{b:02X}"))}}out}
fn name(raw:&str)->String{let lowered=crate::library::card::php_trim(raw).trim_start_matches('#').to_lowercase();let allowed=re!(r"[^\p{L}\p{N}_]");allowed.replace_all(&lowered,"").chars().take(100).collect()}
fn tag(raw:&str)->Value{let name=name(raw);json!({"url":format!("https://mkultra.monster/tags/{}",encode(&name)),"name":name})}
// Mastodon needs a letter in a hashtag; "#842" linked as /tags/842 makes Ice Cubes embed status 842.
fn linkable(name:&str)->bool{name.chars().any(char::is_alphabetic)}
fn retain(tags:&mut Vec<Value>,value:Value){if s(&value,"name").is_empty()||!linkable(s(&value,"name")){return}if let Some(old)=tags.iter_mut().find(|old|old["name"]==value["name"]){*old=value}else{tags.push(value)}}
pub(super) fn escaped_tags(escaped:&str)->(String,Vec<Value>){
 let mut tags=vec![];let re=re!(r"(^|[^A-Za-z0-9_&/%])#([\p{L}\p{N}_]{1,100})");
 let html=re.replace_all(escaped,|c:&regex::Captures|{let value=tag(&c[2]);if s(&value,"name").is_empty()||!linkable(&c[2]){return c[0].into()}let url=crate::library::actions::esc(s(&value,"url"));retain(&mut tags,value);format!("{}<a href=\"{url}\" class=\"mention hashtag\" rel=\"tag\">#<span>{}</span></a>",&c[1],crate::library::actions::esc(&c[2]))}).into_owned();(html,tags)
}
fn protect(input:&str,re:&regex::Regex,hold:&mut Vec<(String,String)>,kind:&str)->String{re.replace_all(input,|c:&regex::Captures|{let key=format!("\u{1}{kind}{}\u{1}",hold.len());hold.push((key.clone(),c[0].into()));key}).into_owned()}
fn restore(mut input:String,hold:&[(String,String)])->String{let mut keys=hold.iter().collect::<Vec<_>>();keys.sort_by_key(|(key,_)|std::cmp::Reverse(key.len()));for(key,value)in keys{input=input.replace(key,value)}input}
pub(super) fn html_tags(html:&str)->(String,Vec<Value>){
 if html.is_empty()||!html.contains('#'){return(html.into(),vec![])}
 if html.contains("class=\"mention hashtag\"")||html.contains("class='mention hashtag'"){
  let html=re!(r#"(?is)<a\b[^>]*\bhref=["']https://mkultra\.monster/tags/[0-9_]+["'][^>]*>(.*?)</a>"#).replace_all(html,|c:&regex::Captures|re!("<[^>]*>").replace_all(&c[1],"").into_owned()).into_owned();let html=html.as_str();
  let mut tags=vec![];for c in re!(r#"(?i)https://mkultra\.monster/tags/([^"\s]+)"#).captures_iter(html){retain(&mut tags,tag(&crate::hidden::raw_percent_decode(&c[1])))}
  if tags.is_empty(){let plain=crate::home_hydrate_ranked::html_entity_decode(&strip_html(html));for c in re!(r"#([\p{L}\p{N}_]{1,100})").captures_iter(&plain){retain(&mut tags,tag(&c[1]))}}
  return(html.into(),tags)
 }
 let mut hold=vec![];let protected=protect(html,re!(r"(?is)<a\b[^>]*>.*?</a>"),&mut hold,"A");let protected=protect(&protected,re!(r"(?i)https?://[^\s<]+"),&mut hold,"U");let(html,tags)=escaped_tags(&protected);(restore(html,&hold),tags)
}
pub(super) fn plain_pack(raw:&str)->Result<Value>{
 let text=crate::home_hydrate_ranked::html_entity_decode(raw);
 if text.contains('@'){bail!("PHP fallback: canonical mention SQL resolver remains unfinished")}
 render_pack(&text,&[])
}
pub(super) fn render_pack(text:&str,mentions:&[Value])->Result<Value>{
 let mut escaped=crate::library::actions::esc(text);let mut mention_hold=vec![];
 let mut sorted=mentions.to_vec();sorted.sort_by_key(|m|std::cmp::Reverse(s(m,"acct").len()));
 for m in &sorted{let acct=s(m,"acct");if let Some((user,host))=acct.split_once('@'){let user=if user.is_empty(){s(m,"username")}else{user};let link=format!("<span class=\"h-card\"><a href=\"{}\" class=\"u-url mention\">@<span>{}</span>@<span>{}</span></a></span>",crate::library::actions::esc(s(m,"url")),crate::library::actions::esc(user),crate::library::actions::esc(host));escaped=escaped.replace(&format!("@{}",crate::library::actions::esc(acct)),&link)}}
 let card_re=re!(r#"(?s)<span class="h-card">.*?</span>"#);
 escaped=protect(&escaped,&card_re,&mut mention_hold,"M");
 let mut by_user:Vec<(String,Option<Value>)>=vec![];
 for m in &sorted{let key=s(m,"username").to_ascii_lowercase();if let Some((_,old))=by_user.iter_mut().find(|(u,_)|u==&key){if let Some(previous)=old{if s(previous,"acct").contains('@')&&!s(m,"acct").contains('@'){*old=Some(m.clone())}else if previous["url"]!=m["url"]{*old=None}}}else{by_user.push((key,Some(m.clone())))}}
 for(_,m)in by_user{let Some(m)=m else{continue};let uname=crate::library::actions::esc(s(&m,"username"));let re=regex::Regex::new(&format!(r"(^|[^A-Za-z0-9_/])@{}",regex::escape(&uname)))?;let link=format!("<span class=\"h-card\"><a href=\"{}\" class=\"u-url mention\">@<span>{uname}</span></a></span>",crate::library::actions::esc(s(&m,"url")));let original=escaped.clone();escaped=re.replace_all(&original,|c:&regex::Captures|{let end=c.get(0).unwrap().end();if original[end..].chars().next().is_some_and(|ch|ch.is_ascii_alphanumeric()||"_.@".contains(ch)){c[0].into()}else{format!("{}{link}",&c[1])}}).into_owned()}
 escaped=protect(&escaped,&card_re,&mut mention_hold,"M");
 let mut tag_hold=vec![];escaped=protect(&escaped,re!(r"<[^>]+>"),&mut tag_hold,"T");let mut hold=vec![];
 let escaped=re!(r"(?i)https?://[^\s<]+").replace_all(&escaped,|c:&regex::Captures|{let trimmed=c[0].trim_end_matches(['.',',',')',';',']','!','?','\'', '"']);let trail=&c[0][trimmed.len()..];let href=crate::library::actions::esc(&crate::home_hydrate_ranked::html_entity_decode(trimmed));let key=format!("\u{1}U{}\u{1}",hold.len());hold.push((key.clone(),format!("<a href=\"{href}\" target=\"_blank\" rel=\"nofollow noopener noreferrer\">{trimmed}</a>{trail}")));key}).into_owned();
 let(html,tags)=escaped_tags(&escaped);let html=restore(restore(restore(html,&hold),&tag_hold),&mention_hold).replace("\r\n","\n").replace('\r',"\n");let blocks=re!(r"\n{2,}").split(&html).filter_map(|part|{let part=crate::library::card::php_trim(part);if part.is_empty(){None}else{Some(format!("<p>{}</p>",part.replace('\n',"<br>\n")))}}).collect::<Vec<_>>();let html=if blocks.is_empty(){"<p></p>".into()}else{blocks.join("\n")};Ok(json!({"content":normalized_html(&html),"mentions":mentions,"tags":tags}))
}
pub(super) fn event_pack(text:&str)->Value {
 let(html,_)=escaped_tags(&crate::library::actions::esc(text));let mut tags=vec![];for c in re!(r"#([\p{L}\p{N}_]{1,100})").captures_iter(text){retain(&mut tags,tag(&c[1]));}
 json!({"content":if html.is_empty(){String::new()}else{format!("<p>{}</p>",html.replace('\n',"<br />\n"))},"mentions":[],"tags":tags})
}
/// Drop Bridgy/Fedibird quote-inline and Misskey RE: blockquotes before plain conversion.
pub(super) fn strip_machine_quote_html(raw:&str)->String {
 let mut text=re!(r#"(?i)<(?:span|p|div)\b[^>]*class="[^"]*\bquote-inline\b[^"]*"[^>]*>[\s\S]*?</(?:span|p|div)>"#).replace_all(raw,"").into_owned();
 if text.to_ascii_lowercase().contains("<blockquote") && re!(r"(?i)RE:\s*https?://").is_match(&text) {
  text=re!(r"(?i)<blockquote\b[^>]*>[\s\S]*?RE:\s*https?://[\s\S]*?</blockquote>").replace_all(&text,"").into_owned();
 }
 text
}
pub(super) fn clean_event_text(raw:&str)->String {
 let prepared=strip_machine_quote_html(raw);
 let decoded=crate::home_hydrate_ranked::html_entity_decode(&prepared);let mut text=crate::library::card::php_trim(&strip_html(&decoded)).to_owned();
 text=re!(r"(?i)^↩\s*re:\s*https?://\S+\s*").replace(&text,"").into_owned();
 // Same cut as PHP `(?<=\S)\R{2,}RE:…$`: keep the commentary character before the blank line.
 text=re!(r"(?i)(\S)(?:\r\n|\n|\r){2,}RE:\s*https?://\S+[^\S\r\n]*(?:(?:\r\n|\n|\r)[^\r\n]*)*$").replace(&text,"$1").into_owned();
 text=re!(r"(?i)^RE:\s*https?://\S+?(?:/notes/[a-f0-9]+|/[0-9]+)").replace(&text,"").into_owned();text=re!(r"(?i)RE:\s*https?://\S+").replace_all(&text,"").into_owned();
 text=re!(r"^↪ QT(?:\s+@\S+:)?\s*").replace(&text,"").into_owned();text=re!(r"[ \t]+").replace_all(&text," ").into_owned();text=re!(r"\n{3,}").replace_all(&text,"\n\n").into_owned();crate::library::card::php_trim(&text).to_owned()
}
// Match ap_masto_content_with_mentions. A standalone letter after a host
// is authored text. Joining it to the host can change the recipient.
fn canonical_mention_text(raw: &str) -> String {
  let mut text=crate::home_hydrate_ranked::html_entity_decode(raw);
  text=re!(r"@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})@bsky\.brid\.gy\b").replace_all(&text,"@$1").into_owned();
  text=re!(r"(?i)@#([\p{L}\p{N}_]+)@(?:[a-z0-9.-]+\.[a-z]{2,})").replace_all(&text,"#$1").into_owned();text=re!(r"@#([\p{L}\p{N}_]+)").replace_all(&text,"#$1").into_owned();
  let previous=text.clone();text=re!(r"(^|[^\w@])(@[\w]+@(?:[a-z0-9-]+\.)+[a-z]{2,})").replace_all(&previous,|c:&regex::Captures|{if previous[c.get(0).unwrap().end()..].chars().next().is_some_and(|ch|ch.is_uppercase()||ch.is_numeric()){format!("{}{} ",&c[1],&c[2])}else{c[0].into()}}).into_owned();
  text
}

impl Projector<'_> {
 pub(super) async fn mention_from_actor(&mut self,actor:&str)->Result<Value>{
  let actor=crate::library::card::php_trim(actor).trim_end_matches('/');
  if actor=="https://mkultra.monster/users/cmdr_nova"||actor.starts_with("https://mkultra.monster/users/cmdr_nova/"){return Ok(json!({"id":"1","username":"cmdr_nova","url":"https://mkultra.monster/users/cmdr_nova","acct":"cmdr_nova"}))}
  let account=self.remote_account(actor).await?;let uri=s(&account,"uri");let url=if uri.starts_with("https://"){uri}else if !actor.is_empty(){actor}else{s(&account,"url")};
  Ok(json!({"id":account["id"],"username":account["username"],"url":url,"acct":account["acct"]}))
 }
 async fn bare_mention(&mut self,user:&str)->Result<Option<Value>>{
  let needle=crate::library::card::php_trim(user).to_ascii_lowercase();if let Some(cached)=self.bare_memo.get(&needle){return Ok(cached.clone())}if needle=="cmdr_nova"{let value=Some(self.mention_from_actor("https://mkultra.monster/users/cmdr_nova").await?);self.bare_memo.insert(needle,value.clone());return Ok(value)}
  // ap_masto_resolve_bare_username tries ap_local_user_by_username first: a
  // bare @user on VAAK names the local account before a same-named remote one.
  let local=if re!(r"^[A-Za-z0-9_]{2,32}$").is_match(crate::library::card::php_trim(user))&&re!(r"^[a-z][a-z0-9_]{1,29}$").is_match(&needle){self.rows(LOCAL_USER,json!({"username":needle})).await?.first().map(|r|s(r,"actor_id").to_owned()).filter(|a|!a.is_empty())}else{None};
  let rows=if local.is_none(){self.rows(BARE_ACTORS,json!({"username":needle})).await?}else{Vec::new()};
  let value=if let Some(actor)=local{Some(self.mention_from_actor(&actor).await?)}else if let Some(row)=rows.first(){Some(self.mention_from_actor(s(row,"actor_id")).await?)}else{None};self.bare_memo.insert(needle,value.clone());Ok(value)
 }
 pub(super) async fn canonical_pack(&mut self,raw:&str)->Result<Value>{self.canonical_pack_with_actors(raw,&[]).await}
 pub(super) async fn canonical_pack_with_actors(&mut self,raw:&str,extra:&[String])->Result<Value>{
  let mut text=canonical_mention_text(raw);
  let mut mentions:Vec<Value>=vec![];for actor in extra{if !actor.is_empty(){let mention=self.mention_from_actor(actor).await?;if let Some(old)=mentions.iter_mut().find(|m|s(m,"acct").eq_ignore_ascii_case(s(&mention,"acct"))){*old=mention}else{mentions.push(mention)}}}
  let mut known:Vec<String>=mentions.iter().map(|m|crate::library::card::php_trim(s(m,"username")).to_owned()).filter(|u|!u.is_empty()&re!(r"^\w+$").is_match(u)).collect();known.sort_by_key(|u|std::cmp::Reverse(u.len()));known.dedup_by(|a,b|a.eq_ignore_ascii_case(b));
  for user in known{let previous=text.clone();let re=regex::Regex::new(&format!(r"(^|[^\w@])@({})",regex::escape(&user)))?;text=re.replace_all(&previous,|c:&regex::Captures|{if previous[c.get(0).unwrap().end()..].chars().next().is_some_and(|ch|ch.is_uppercase()||ch.is_numeric()){format!("{}@{} ",&c[1],&c[2])}else{c[0].into()}}).into_owned();}
  let previous=text.clone();text=re!(r"(^|[^A-Za-z0-9_])(@[A-Za-z0-9_]+@mkultra\.monster)([\p{L}\p{N}][\p{L}\p{N}_-]*)").replace_all(&previous,|c:&regex::Captures|{if previous[c.get(0).unwrap().end()..].chars().next().is_none_or(|ch|ch.is_whitespace()||ch.is_ascii_punctuation()){format!("{}{} {}",&c[1],&c[2],&c[3])}else{c[0].into()}}).into_owned();
  let tokens=re!(r"(^|[^\w@])@([A-Za-z][\w]{1,40})").captures_iter(&text).filter(|c|text[c.get(0).unwrap().end()..].chars().next().is_none_or(|ch|!(ch.is_alphanumeric()||"_@.".contains(ch)))).map(|c|(c.get(0).unwrap().start(),c.get(0).unwrap().end(),c[1].to_owned(),c[2].to_owned())).collect::<Vec<_>>();
  let mut replacements=vec![];for(start,end,prefix,token)in tokens{if self.bare_mention(&token).await?.is_some(){continue}let offsets=token.char_indices().map(|(i,_)|i).chain(std::iter::once(token.len())).collect::<Vec<_>>();for n in (2..offsets.len()-1).rev(){let split=offsets[n];if self.bare_mention(&token[..split]).await?.is_some(){replacements.push((start,end,format!("{prefix}@{} {}",&token[..split],&token[split..])));break}}}for(start,end,value)in replacements.into_iter().rev(){text.replace_range(start..end,&value)}
  for c in re!(r"(^|[^A-Za-z0-9_])@([A-Za-z0-9_]+)@([a-z0-9.-]+\.[a-z]{2,})").captures_iter(&text){let acct=format!("{}@{}",&c[2],c[3].to_ascii_lowercase());if mentions.iter().any(|m|s(m,"acct").eq_ignore_ascii_case(&acct)){continue}let mut m=self.mention_from_actor(&format!("https://{}/users/{}",c[3].to_ascii_lowercase(),encode(&c[2]))).await?;m["acct"]=json!(acct);m["username"]=json!(&c[2]);mentions.push(m)}
  for c in re!(r"(^|[^A-Za-z0-9_@])@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})").captures_iter(&text){if text[c.get(0).unwrap().end()..].chars().next().is_some_and(|ch|ch.is_ascii_alphanumeric()||".@".contains(ch)){continue}let handle=c[2].to_ascii_lowercase();if mentions.iter().any(|m|s(m,"username").eq_ignore_ascii_case(&handle)||s(m,"acct").eq_ignore_ascii_case(&handle)){continue}if handle.ends_with(".brid.gy"){continue}
   let mut rows=self.rows(BRIDGY_HANDLE,json!({"username":handle})).await?;
   if rows.is_empty(){rows=self.rows(ANY_HANDLE,json!({"username":handle})).await?}if let Some(row)=rows.first(){let actor=s(row,"actor_id").trim_end_matches('/');if actor.starts_with("https://"){mentions.push(self.mention_from_actor(actor).await?)}}
  }
  for c in re!(r"(^|[^A-Za-z0-9_@])@([A-Za-z0-9_]{2,32})").captures_iter(&text){let end=c.get(0).unwrap().end();if text[end..].chars().next().is_some_and(|ch|ch.is_ascii_alphanumeric()||"_@".contains(ch)){continue}let user=&c[2];if mentions.iter().any(|m|s(m,"username").eq_ignore_ascii_case(user)){continue}if let Some(m)=self.bare_mention(user).await?{if let Some(old)=mentions.iter_mut().find(|old|s(old,"acct").eq_ignore_ascii_case(s(&m,"acct"))){*old=m}else{mentions.push(m)}}}
  render_pack(&text,&mentions)
 }
}
const BARE_ACTORS:&str="SELECT to_jsonb(a) FROM remote_actors a WHERE lower(username)=$1::jsonb->>'username' ORDER BY updated_at DESC LIMIT 3";
const LOCAL_USER:&str="SELECT jsonb_build_object('actor_id',u.actor_id) FROM ap_users u WHERE lower(u.username)=$1::jsonb->>'username' AND u.disabled_at IS NULL LIMIT 1";
const BRIDGY_HANDLE:&str="SELECT to_jsonb(a) FROM remote_actors a WHERE lower(username)=$1::jsonb->>'username' AND(host LIKE '%.brid.gy' OR host='brid.gy' OR actor_id LIKE 'https://bsky.brid.gy/%') ORDER BY updated_at DESC LIMIT 1";
const ANY_HANDLE:&str="SELECT to_jsonb(a) FROM remote_actors a WHERE lower(username)=$1::jsonb->>'username' ORDER BY updated_at DESC LIMIT 1";
impl crate::library::body::BodyMentionResolver for Projector<'_>{
 async fn remote_username_actor(&mut self,needle:&str)->Result<Option<String>>{Ok(self.rows(BARE_ACTORS,json!({"username":needle})).await?.first().map(|r|s(r,"actor_id").to_owned()))}
 async fn local_username_actor(&mut self,needle:&str)->Result<Option<String>>{Ok(self.rows(LOCAL_USER,json!({"username":needle})).await?.first().map(|r|s(r,"actor_id").to_owned()))}
 async fn bridgy_handle_actor(&mut self,handle:&str)->Result<Option<String>>{Ok(self.rows(BRIDGY_HANDLE,json!({"username":handle})).await?.first().map(|r|s(r,"actor_id").to_owned()))}
 async fn any_handle_actor(&mut self,handle:&str)->Result<Option<String>>{Ok(self.rows(ANY_HANDLE,json!({"username":handle})).await?.first().map(|r|s(r,"actor_id").to_owned()))}
 async fn mention(&mut self,actor:&str)->Result<crate::library::body::BodyMention>{let m=self.mention_from_actor(actor).await?;Ok(crate::library::body::BodyMention{acct:s(&m,"acct").into(),username:s(&m,"username").into(),url:s(&m,"url").into()})}
}
/// Every actor-cache snapshot the discovery read, rechecked like the other
/// projector dependencies before raw cards are published.
#[derive(Clone)]
pub(crate) struct RawBodyMentionProof(Vec<Dependency>);
impl RawBodyMentionProof{pub(crate) async fn require_current(&self,db:&Client)->Result<()>{require_dependencies(db,&self.0,"PHP fallback: raw body mention cache changed before publication").await}}
/// admin_linkify_body_html's own discovery for a raw outbox body. Read-only:
/// the account helper's warm/remember effects are cache upkeep, not painted.
pub(crate) async fn raw_body_mentions(db:&Client,owner:i64,plain:&str,owner_actor:&str,self_key:&str,self_actor:&str)->Result<(crate::library::body::DiscoveredBody,RawBodyMentionProof)>{
 let mut projector=Projector{db,php_web_urls:false,owner,dependencies:Vec::new(),static_counts:Vec::new(),effects:Vec::new(),source_index:0,account_memo:Default::default(),bare_memo:Default::default(),cache:Vec::new(),graphs:Vec::new(),path:Vec::new()};
 let body=crate::library::body::discover_mentions(plain,owner_actor,self_key,self_actor,&mut projector).await?;
 if !projector.cache.is_empty()||!projector.graphs.is_empty(){bail!("PHP fallback: raw body mention discovery deferred projection")}
 Ok((body,RawBodyMentionProof(projector.dependencies)))
}
#[cfg(test)]
mod tests{
 use super::*;
 use crate::library::body::{BodyMention,BodyMentionResolver};
 /// Projector SQL, with the account helper answering the looked-up actor.
 struct SqlOnly<'a,'b>(&'b mut Projector<'a>);
 impl BodyMentionResolver for SqlOnly<'_,'_>{
  async fn remote_username_actor(&mut self,needle:&str)->Result<Option<String>>{self.0.remote_username_actor(needle).await}
  async fn local_username_actor(&mut self,needle:&str)->Result<Option<String>>{self.0.local_username_actor(needle).await}
  async fn bridgy_handle_actor(&mut self,handle:&str)->Result<Option<String>>{self.0.bridgy_handle_actor(handle).await}
  async fn any_handle_actor(&mut self,handle:&str)->Result<Option<String>>{self.0.any_handle_actor(handle).await}
  async fn mention(&mut self,actor:&str)->Result<BodyMention>{Ok(BodyMention{acct:"x".into(),username:"x".into(),url:actor.into()})}
 }
 #[tokio::test]
 #[ignore="opt-in disposable PostgreSQL actual PHP raw body mention SQL differential"]
 async fn actual_php_raw_mention_lookups_postgres(){
  let connection=std::env::var("LIBRARY_FIXTURE_DB").expect("disposable PG");assert!(connection.contains("/tmp/"));
  let bin=std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../../api/bin");
  let fixture=std::process::Command::new(bin.join("php-policy-test")).arg(bin.join("profile-raw-mention-reference.php")).output().unwrap();assert!(fixture.status.success(),"{}",String::from_utf8_lossy(&fixture.stderr));
  let fixture:Value=serde_json::from_slice(&fixture.stdout).unwrap();let fixture=&fixture["fixture"];
  let db=crate::db::connect(&connection).await.unwrap();let schema=format!("raw_mentions_{}",std::process::id());
  db.batch_execute(&format!("CREATE SCHEMA {schema};SET search_path TO {schema};CREATE TABLE remote_actors(actor_id TEXT PRIMARY KEY,username TEXT,display_name TEXT,host TEXT,icon_source_url TEXT,image_source_url TEXT,updated_at TEXT NOT NULL,summary TEXT,profile_json TEXT);CREATE TABLE ap_users(id BIGINT PRIMARY KEY,username TEXT NOT NULL UNIQUE,actor_key TEXT,actor_id TEXT NOT NULL UNIQUE,disabled_at TEXT)")).await.unwrap();
  for row in fixture["remote_actors"].as_array().unwrap(){db.execute("INSERT INTO remote_actors(actor_id,username,host,updated_at) SELECT $1::jsonb->>'actor_id',$1::jsonb->>'username',$1::jsonb->>'host',$1::jsonb->>'updated_at'",&[row]).await.unwrap();}
  for row in fixture["ap_users"].as_array().unwrap(){db.execute("INSERT INTO ap_users(id,username,actor_id,disabled_at) SELECT ($1::jsonb->>'id')::bigint,$1::jsonb->>'username',$1::jsonb->>'actor_id',$1::jsonb->>'disabled_at'",&[row]).await.unwrap();}
  let names=["alice.bsky.social","ALICE.bsky.social","custom.example","Gargron","gargron","dup","DUP","luna","Luna","ghost","fixture","nobody","cmdr_nova","eliza","x.bsky.social","foo.brid.gy","bob","l"];
  let config:tokio_postgres::Config=connection.parse().unwrap();
  let host=config.get_hosts().iter().find_map(|h|match h{tokio_postgres::config::Host::Unix(path)=>Some(path.to_string_lossy().into_owned()),_=>None}).expect("unix socket fixture");
  let dsn=format!("pgsql:host={host};dbname={};user={};options=--search_path={schema}",config.get_dbname().unwrap_or("postgres"),config.get_user().unwrap_or("postgres"));
  let mut php=std::process::Command::new(bin.join("php-policy-test")).arg(bin.join("profile-raw-mention-reference.php")).arg(&dsn).stdin(std::process::Stdio::piped()).stdout(std::process::Stdio::piped()).stderr(std::process::Stdio::piped()).spawn().unwrap();
  {use std::io::Write;php.stdin.take().unwrap().write_all(&serde_json::to_vec(&names).unwrap()).unwrap();}
  let php=php.wait_with_output().unwrap();assert!(php.status.success(),"{}",String::from_utf8_lossy(&php.stderr));
  let expected:Vec<Value>=serde_json::from_slice(&php.stdout).unwrap();
  let mut projector=Projector{db:&db,php_web_urls:false,owner:0,dependencies:Vec::new(),static_counts:Vec::new(),effects:Vec::new(),source_index:0,account_memo:Default::default(),bare_memo:Default::default(),cache:Vec::new(),graphs:Vec::new(),path:Vec::new()};
  for(name,php)in names.iter().zip(&expected){
   let(bsky,bare)=crate::library::body::lookups_for_test(&mut SqlOnly(&mut projector),name).await.unwrap();
   assert_eq!(json!({"name":name,"bsky":bsky,"bare":bare}),*php,"actual PHP raw mention lookup {name}");
  }
  let proof=RawBodyMentionProof(projector.dependencies);proof.require_current(&db).await.unwrap();
  db.execute("UPDATE remote_actors SET updated_at='2027-01-01T00:00:00Z' WHERE actor_id='https://a.example/users/dup'",&[]).await.unwrap();
  assert!(proof.require_current(&db).await.is_err(),"a changed cached actor must reject the admitted discovery");
  db.batch_execute(&format!("SET search_path TO public;DROP SCHEMA {schema} CASCADE")).await.unwrap();
 }
 #[test]
 fn mention_host_preserves_authored_separator() {
     let actor = json!({"acct":"ada@remote.wales","username":"ada","url":"https://remote.wales/users/ada"});
     for tail in [" i think", " a reply", " i, yes", " a b c", "\ni agree", " x"] {
         let body = format!("@ada@remote.wales{tail}");
         let text = canonical_mention_text(&body);
         assert_eq!(text, body);
         let pack = render_pack(&text, std::slice::from_ref(&actor)).unwrap();
         assert!(s(&pack, "content").contains("href=\"https://remote.wales/users/ada\""));
     }
 }

 #[test]
 fn actual_canonical_entity_helpers() {
     // Use this checkout's PHP output, never a stale capture from another build.
     let bin = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../../api/bin");
     let output = std::process::Command::new(bin.join("php-policy-test"))
         .arg(bin.join("local-profile-entity-helper-reference.php"))
         .arg("-")
         .output()
         .expect("run PHP entity reference");
     assert!(output.status.success(), "{}", String::from_utf8_lossy(&output.stderr));
     let reference: Value = serde_json::from_slice(&output.stdout).unwrap();
     let cases = reference["captures"].as_array().unwrap();
     assert_eq!(cases.len(), 28);
     let mut counts = std::collections::HashMap::<String, usize>::new();
     for row in cases {
         *counts.entry(s(row, "helper").into()).or_default() += 1;
         let input = s(row, "input");
         let actual = match s(row, "helper") {
             "plain_pack" => plain_pack(input).unwrap(),
             "escaped_tags" => {
                 let (html, tags) = escaped_tags(input);
                 json!([html, tags])
             }
             "html_tags" => {
                 let (html, tags) = html_tags(input);
                 json!({"html": html, "tags": tags})
             }
             _ => panic!("unknown actual entity helper"),
         };
         assert_eq!(actual, row["expected"], "{} {:?}", row["helper"], row["input"]);
     }
     assert_eq!(counts.get("plain_pack"), Some(&11));
     assert_eq!(counts.get("escaped_tags"), Some(&11));
     assert_eq!(counts.get("html_tags"), Some(&6));
 }
 #[test]
 fn digit_only_hashtags_stay_plain_text() {
  // Ice Cubes embeds GET /statuses/842 for any same-server link ending in digits.
  let (html, tags) = escaped_tags("ep #842 of #Vtuber in #2026");
  assert!(!html.contains("/tags/842") && !html.contains("/tags/2026"), "{html}");
  assert!(html.contains("/tags/vtuber"), "{html}");
  assert_eq!(tags.len(), 1);
  let stored = "<p><a href=\"https://mkultra.monster/tags/842\" class=\"mention hashtag\" rel=\"tag\">#<span>842</span></a> <a href=\"https://mkultra.monster/tags/vtuber\" class=\"mention hashtag\" rel=\"tag\">#<span>Vtuber</span></a></p>";
  let (html, tags) = html_tags(stored);
  assert!(!html.contains("/tags/842") && html.contains("#842"), "{html}");
  assert!(html.contains("/tags/vtuber"), "{html}");
  assert_eq!(tags.len(), 1);
 }
 #[test]
 fn reply_context_cleanup_matches_api_plain_rules() {
  let misskey = "nice thread\n\nRE: https://misskey.example/notes/abc123\nhell yup, the goat as usual";
  assert_eq!(clean_event_text(misskey), "nice thread");
  let leading = "RE: https://misskey.example/notes/abc123\nI disagree with the quote";
  assert_eq!(clean_event_text(leading), "I disagree with the quote");
  let bsky = "↩ re: https://bsky.app/profile/alice.test/post/abc123\n\n@cmdr_nova big ups https://youtu.be/Z0Uh3OJCx3o";
  assert_eq!(clean_event_text(bsky), "@cmdr_nova big ups https://youtu.be/Z0Uh3OJCx3o");
  let authored = "↩ I meant the other post\n\nsecond paragraph stays";
  assert_eq!(clean_event_text(authored), authored);
  // Ice Cubes screenshot shape. The plain cleaner keeps an authored ↩ line.
  // Mastodon API reply HTML drops that leading paragraph only when the status is a reply.
  let ice = "↩ hell yup, the goat as usual\n\n@cmdr_nova big ups https://youtu.be/Z0Uh3OJCx3o?si=-2MIb_0WE3_AACdV";
  assert_eq!(clean_event_text(ice), ice);
  let crlf = "nice thread\r\n\r\nRE: https://misskey.example/notes/abc123\r\nhell yup, the goat as usual";
  assert_eq!(clean_event_text(crlf), "nice thread");
  let leading_blank = "\n\nRE: https://misskey.example/notes/abc123\nkeep me";
  assert_eq!(clean_event_text(leading_blank), "keep me");
  let inline = "<p>@cmdr_nova big ups</p><span class=\"quote-inline\">hell yup, the goat as usual<br>RE: <a href=\"https://mkultra.monster/users/cmdr_nova/notes/abc123\">https://mkultra.monster/users/cmdr_nova/notes/abc123</a></span>";
  let cleaned = clean_event_text(inline);
  assert!(cleaned.contains("@cmdr_nova big ups"), "{cleaned}");
  assert!(!cleaned.contains("hell yup"), "{cleaned}");
  assert!(!cleaned.contains("notes/abc123"), "{cleaned}");
 }
}
