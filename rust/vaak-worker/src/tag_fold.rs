//! Fold a trailing wall of hashtags into one small "N hashtags" line that
//! opens on tap (a `<details>`, so no script is needed).
//!
//! Many fediverse posts end in a paragraph of nothing but tags. The painters
//! hand their finished body HTML here; only what people see changes. Search,
//! followed tags, trends and the Mastodon API still get the full text.

use std::borrow::Cow;

/// Fewer tags than this stay as they are: a line of one or two tags reads fine.
const MIN_TAGS: usize = 3;

/// The body HTML with its trailing hashtag paragraph or line folded, or the
/// same HTML when it doesn't end in one (or is nothing but tags).
pub(crate) fn fold(html: &str) -> Cow<'_, str> {
    let body = html.trim_end();
    let Some(mut cut) = tail_start(body) else {
        return Cow::Borrowed(html);
    };
    let mut count = match tag_count(&body[cut..]) {
        Some(n) if n > 0 => n,
        _ => return Cow::Borrowed(html),
    };
    // A wall often runs over several lines or paragraphs: take in every
    // tag-only line above the last one too.
    while let Some(prev) = tail_start(&body[..cut]) {
        match tag_count(&body[prev..cut]) {
            Some(n) if !visible_text(&body[..prev]).trim().is_empty() => {
                count += n;
                cut = prev;
            }
            _ => break,
        }
    }
    if count < MIN_TAGS {
        return Cow::Borrowed(html);
    }
    let (head, tail) = body.split_at(cut);
    if visible_text(head).trim().is_empty() {
        return Cow::Borrowed(html);
    }
    // A tail cut at a line break inside a <p> closes that <p> first and
    // reopens one for the tags, so the <details> never sits inside a
    // paragraph and every <p> stays balanced.
    let head = strip_trailing_breaks(head);
    let tail = strip_leading_breaks(tail);
    let (head, tail) = if !tail.starts_with("<p") && tail.ends_with("</p>") {
        (format!("{head}</p>"), format!("<p>{tail}"))
    } else {
        (head.to_string(), tail.to_string())
    };
    Cow::Owned(format!(
        "{head}<details class=\"tag-fold\"><summary class=\"tag-fold__summary\">{count} hashtags</summary><div class=\"tag-fold__tags\">{tail}</div></details>"
    ))
}

/// Where the last paragraph or line starts: the last `<p>`/`<p ...>`,
/// `<br`, or newline.
fn tail_start(body: &str) -> Option<usize> {
    [body.rfind("<p>"), body.rfind("<p "), body.rfind("<br"), body.rfind('\n')]
        .into_iter()
        .flatten()
        .filter(|&at| at > 0)
        .max()
}

fn strip_trailing_breaks(mut s: &str) -> &str {
    loop {
        let t = s.trim_end();
        match t.rfind("<br") {
            Some(at) if t.ends_with('>') && !t[at..].contains("</") && t[at..].matches('>').count() == 1 => s = &t[..at],
            _ => return t,
        }
    }
}

fn strip_leading_breaks(mut s: &str) -> &str {
    loop {
        let t = s.trim_start();
        if let Some(rest) = t.strip_prefix("<br") {
            match rest.find('>') {
                Some(end) => s = &rest[end + 1..],
                None => return t,
            }
        } else {
            return t;
        }
    }
}

/// The number of hashtags when the tail's text is only hashtags.
fn tag_count(tail: &str) -> Option<usize> {
    let text = visible_text(tail);
    let mut n = 0;
    for word in text.split_whitespace() {
        let tag = word.strip_prefix('#')?;
        if tag.is_empty() || !tag.chars().all(|c| c.is_alphanumeric() || c == '_' || c == '#') {
            return None;
        }
        // "#a#b" written without spaces still counts each tag.
        n += word.matches('#').count();
    }
    Some(n)
}

/// Text outside tags, with the few entities a body uses for spaces decoded.
fn visible_text(html: &str) -> String {
    let mut out = String::with_capacity(html.len());
    let mut tag = String::new();
    let mut in_tag = false;
    for c in html.chars() {
        match c {
            '<' => {
                in_tag = true;
                tag.clear();
            }
            '>' if in_tag => {
                in_tag = false;
                // Inline tags (a, span) sit inside a word; blocks and breaks split words.
                let name = tag.trim_start_matches('/').split(|c: char| c.is_whitespace() || c == '/').next().unwrap_or("");
                if matches!(name.to_ascii_lowercase().as_str(), "p" | "br" | "div" | "li") {
                    out.push(' ');
                }
            }
            _ if in_tag => tag.push(c),
            _ => out.push(c),
        }
    }
    out.replace("&nbsp;", " ").replace("&#32;", " ")
}

#[cfg(test)]
mod tests {
    use super::fold;

    const TAG: &str = "<a href=\"?view=search&amp;q=%23cats\" class=\"mention hashtag\">#<span>cats</span></a>";

    #[test]
    fn folds_a_trailing_tag_paragraph() {
        let html = format!("<p>My cat sat on a laptop.</p><p>{TAG} #dogs #pets #caturday</p>");
        let out = fold(&html);
        assert!(out.starts_with("<p>My cat sat on a laptop.</p><details class=\"tag-fold\">"), "{out}");
        assert!(out.contains(">4 hashtags</summary>"), "{out}");
        assert!(out.contains(&format!("<div class=\"tag-fold__tags\"><p>{TAG} #dogs")), "{out}");
        assert!(out.ends_with("</p></div></details>"), "{out}");
    }

    #[test]
    fn folds_a_last_line_after_a_break_and_keeps_paragraphs_valid() {
        let html = "<p>Sunset over the bay<br><br>#photo #sunset #sea</p>";
        let out = fold(html);
        assert_eq!(
            out,
            "<p>Sunset over the bay</p><details class=\"tag-fold\"><summary class=\"tag-fold__summary\">3 hashtags</summary><div class=\"tag-fold__tags\"><p>#photo #sunset #sea</p></div></details>"
        );
    }

    #[test]
    fn folds_plain_text_bodies() {
        let out = fold("New track is out!\n\n#music #synthwave #newmusic #indie\n");
        assert!(out.starts_with("New track is out!<details"), "{out}");
        assert!(out.contains(">4 hashtags<"), "{out}");
    }

    #[test]
    fn leaves_short_tag_lines_mixed_lines_and_tag_only_posts() {
        for html in [
            "<p>Hello</p><p>#one #two</p>",
            "<p>Hello</p><p>#one #two and some words</p>",
            "<p>#one #two #three #four</p>",
            "#one #two #three",
            "Just text, no tags at all.",
            "<p>Ends with a link</p><p><a href=\"https://x.test\">x.test</a></p>",
        ] {
            assert_eq!(fold(html), html, "{html}");
        }
    }

    #[test]
    fn counts_tags_written_without_spaces() {
        let out = fold("Look\n#a#b #c");
        assert!(out.contains(">3 hashtags<"), "{out}");
    }

    #[test]
    fn folds_paragraphs_that_carry_attributes() {
        // The feed painter rewrites later paragraphs to <p style=...>, and the
        // first plain <p> used to hide them from the search.
        let html = format!("<p>Hello world</p><p style=\"margin-top:0.45em\">{TAG} #b #c</p>");
        let out = fold(&html);
        assert!(out.starts_with("<p>Hello world</p><details class=\"tag-fold\">"), "{out}");
        assert!(out.contains(">3 hashtags<"), "{out}");
    }

    #[test]
    fn folds_walls_over_several_lines_and_paragraphs() {
        let out = fold("<p>Hello world</p><p style=\"x\">#a #b<br>#c #d</p>");
        assert!(out.starts_with("<p>Hello world</p><details"), "{out}");
        assert!(out.contains(">4 hashtags<"), "{out}");
        assert!(out.contains("#a #b<br>#c #d</p></div>"), "{out}");
        let out = fold("<p>Hello world<br>#a #b</p><p>#c #d</p>");
        assert_eq!(
            out,
            "<p>Hello world</p><details class=\"tag-fold\"><summary class=\"tag-fold__summary\">4 hashtags</summary><div class=\"tag-fold__tags\"><p>#a #b</p><p>#c #d</p></div></details>"
        );
        let out = fold("Hello\n\n#a #b\n\n#c");
        assert!(out.starts_with("Hello<details") && out.contains(">3 hashtags<"), "{out}");
        assert_eq!(fold("<p>#a #b</p><p>#c #d</p>"), "<p>#a #b</p><p>#c #d</p>");
    }
}
