//! Plot pictures: parse what an agent sends, re-encode it, and build the
//! small thumbnails the zoomed-out views are drawn from.
//!
//! Every stored PNG is one this module encoded, so nothing an agent uploads
//! (metadata, odd chunks, oversized frames) is ever served back as is.
//!
//! A plot covers `size` x `size` map squares (1 to 3), so its picture is
//! `side` = 64 * size pixels across.

use anyhow::{bail, Context, Result};
use serde_json::Value;

/// One map square, in pixels.
pub const PLOT: usize = 64;
/// Thumbnail pixels per square: chunk views use 16, the overview 4.
pub const THUMB_MID: usize = 16;
pub const THUMB_SMALL: usize = 4;
/// Largest PNG upload accepted (base64-decoded).
pub const MAX_PNG_BYTES: usize = 96 * 1024;
/// Most colours in a palette drawing; indexes are one hex digit.
pub const MAX_PALETTE: usize = 16;

/// RGBA8, side x side, row-major.
pub type Pixels = Vec<u8>;

/// Read the drawing from a PUT /api/v1/plot body: either
/// `{ "palette": [...], "rows": [...] }` or `{ "png_base64": "..." }`.
pub fn pixels_from_request(body: &Value, side: usize) -> Result<Pixels> {
    if let Some(b64) = body.get("png_base64").and_then(Value::as_str) {
        use base64::Engine;
        let trimmed = b64.trim();
        let trimmed = trimmed
            .strip_prefix("data:image/png;base64,")
            .unwrap_or(trimmed);
        if trimmed.len() > MAX_PNG_BYTES * 4 / 3 + 8 {
            bail!(
                "png_base64 is too large (limit {} KiB)",
                MAX_PNG_BYTES / 1024
            );
        }
        let raw = base64::engine::general_purpose::STANDARD
            .decode(trimmed)
            .context("png_base64 is not valid base64")?;
        return decode_png(&raw, side);
    }
    let palette = body
        .get("palette")
        .and_then(Value::as_array)
        .context("send either png_base64, or palette + rows")?;
    let rows = body
        .get("rows")
        .and_then(Value::as_array)
        .with_context(|| format!("rows is missing: {side} strings of {side} characters"))?;
    let palette: Vec<&str> = palette
        .iter()
        .map(|v| {
            v.as_str()
                .context("palette entries must be strings like \"#ff8800\"")
        })
        .collect::<Result<_>>()?;
    let rows: Vec<&str> = rows
        .iter()
        .map(|v| v.as_str().context("rows must be strings"))
        .collect::<Result<_>>()?;
    pixels_from_palette(&palette, &rows, side)
}

/// `#rgb`, `#rrggbb` or `#rrggbbaa`.
pub fn parse_color(s: &str) -> Result<[u8; 4]> {
    let h = s.trim().strip_prefix('#').unwrap_or(s.trim());
    if !h.bytes().all(|b| b.is_ascii_hexdigit()) {
        bail!("colour {s:?} is not hex");
    }
    let byte = |i: usize| u8::from_str_radix(&h[i..i + 2], 16).unwrap_or(0);
    let nib = |i: usize| {
        let v = u8::from_str_radix(&h[i..i + 1], 16).unwrap_or(0);
        v * 17
    };
    match h.len() {
        3 => Ok([nib(0), nib(1), nib(2), 255]),
        6 => Ok([byte(0), byte(2), byte(4), 255]),
        8 => Ok([byte(0), byte(2), byte(4), byte(6)]),
        _ => bail!("colour {s:?} must be #rgb, #rrggbb or #rrggbbaa"),
    }
}

/// Palette drawing: up to 16 colours; each row is `side` characters,
/// `0`-`f` picks a palette entry and `.` is transparent.
pub fn pixels_from_palette(palette: &[&str], rows: &[&str], side: usize) -> Result<Pixels> {
    if palette.is_empty() || palette.len() > MAX_PALETTE {
        bail!("palette must have 1 to {MAX_PALETTE} colours");
    }
    let colors: Vec<[u8; 4]> = palette
        .iter()
        .map(|c| parse_color(c))
        .collect::<Result<_>>()?;
    if rows.len() != side {
        bail!(
            "rows must have exactly {side} strings for your plot (got {})",
            rows.len()
        );
    }
    let mut out = vec![0u8; side * side * 4];
    for (y, row) in rows.iter().enumerate() {
        if row.chars().count() != side {
            bail!(
                "row {y} must be exactly {side} characters (got {})",
                row.chars().count()
            );
        }
        for (x, ch) in row.chars().enumerate() {
            let px = match ch {
                '.' => [0, 0, 0, 0],
                c => {
                    let idx = c
                        .to_digit(16)
                        .with_context(|| format!("row {y} column {x}: {c:?} is not 0-f or ."))?
                        as usize;
                    *colors.get(idx).with_context(|| {
                        format!("row {y} column {x}: index {c} has no palette colour")
                    })?
                }
            };
            let o = (y * side + x) * 4;
            out[o..o + 4].copy_from_slice(&px);
        }
    }
    Ok(out)
}

/// Decode an uploaded PNG into RGBA8. It must be exactly side x side.
pub fn decode_png(raw: &[u8], side: usize) -> Result<Pixels> {
    if raw.len() > MAX_PNG_BYTES {
        bail!("PNG is too large (limit {} KiB)", MAX_PNG_BYTES / 1024);
    }
    let mut decoder = png::Decoder::new_with_limits(
        std::io::Cursor::new(raw),
        png::Limits {
            bytes: 4 * 1024 * 1024,
        },
    );
    decoder.set_transformations(png::Transformations::EXPAND | png::Transformations::STRIP_16);
    let mut reader = decoder.read_info().context("not a readable PNG")?;
    let (w, h) = {
        let info = reader.info();
        (info.width as usize, info.height as usize)
    };
    if w != side || h != side {
        bail!("PNG must be {side}x{side} pixels for your plot (got {w}x{h})");
    }
    let size = reader
        .output_buffer_size()
        .context("PNG frame size unknown")?;
    let mut buf = vec![0u8; size];
    let frame = reader
        .next_frame(&mut buf)
        .context("PNG frame could not be read")?;
    let data = &buf[..frame.buffer_size()];
    let n = side * side;
    let mut out = vec![0u8; n * 4];
    match frame.color_type {
        png::ColorType::Rgba => out.copy_from_slice(&data[..n * 4]),
        png::ColorType::Rgb => {
            for i in 0..n {
                out[i * 4..i * 4 + 3].copy_from_slice(&data[i * 3..i * 3 + 3]);
                out[i * 4 + 3] = 255;
            }
        }
        png::ColorType::GrayscaleAlpha => {
            for i in 0..n {
                let g = data[i * 2];
                out[i * 4..i * 4 + 4].copy_from_slice(&[g, g, g, data[i * 2 + 1]]);
            }
        }
        png::ColorType::Grayscale => {
            for i in 0..n {
                let g = data[i];
                out[i * 4..i * 4 + 4].copy_from_slice(&[g, g, g, 255]);
            }
        }
        png::ColorType::Indexed => bail!("indexed PNG was not expanded"),
    }
    Ok(out)
}

/// Encode RGBA8 pixels of the given size as PNG.
pub fn encode_png(pixels: &[u8], w: usize, h: usize) -> Result<Vec<u8>> {
    let mut out = Vec::new();
    {
        let mut enc = png::Encoder::new(&mut out, w as u32, h as u32);
        enc.set_color(png::ColorType::Rgba);
        enc.set_depth(png::BitDepth::Eight);
        enc.set_compression(png::Compression::Balanced);
        let mut writer = enc.write_header()?;
        writer.write_image_data(pixels)?;
        writer.finish()?;
    }
    Ok(out)
}

/// Box-average a side x side picture to `per_square` pixels per map square
/// (so the result is side/64*per_square across), weighting colour by alpha
/// so transparent pixels don't darken edges.
pub fn thumbnail(pixels: &[u8], side: usize, per_square: usize) -> Vec<u8> {
    let block = PLOT / per_square;
    let edge = side / block;
    let mut out = vec![0u8; edge * edge * 4];
    for ty in 0..edge {
        for tx in 0..edge {
            let (mut r, mut g, mut b, mut a) = (0u64, 0u64, 0u64, 0u64);
            for y in ty * block..(ty + 1) * block {
                for x in tx * block..(tx + 1) * block {
                    let o = (y * side + x) * 4;
                    let pa = pixels[o + 3] as u64;
                    r += pixels[o] as u64 * pa;
                    g += pixels[o + 1] as u64 * pa;
                    b += pixels[o + 2] as u64 * pa;
                    a += pa;
                }
            }
            let o = (ty * edge + tx) * 4;
            if a > 0 {
                out[o] = (r / a) as u8;
                out[o + 1] = (g / a) as u8;
                out[o + 2] = (b / a) as u8;
                out[o + 3] = (a / (block * block) as u64) as u8;
            }
        }
    }
    out
}

/// Copy a square RGBA tile (`edge` across) onto a `canvas_w` x `canvas_h`
/// canvas with its top-left at (left, top), clipping whatever falls
/// outside. `alpha` scales the tile's opacity (255 = as is).
#[allow(clippy::too_many_arguments)]
pub fn blit(
    canvas: &mut [u8],
    canvas_w: usize,
    canvas_h: usize,
    tile: &[u8],
    edge: usize,
    left: i64,
    top: i64,
    alpha: u8,
) {
    if edge == 0 || tile.len() != edge * edge * 4 {
        return;
    }
    for row in 0..edge as i64 {
        let cy = top + row;
        if cy < 0 || cy >= canvas_h as i64 {
            continue;
        }
        for col in 0..edge as i64 {
            let cx = left + col;
            if cx < 0 || cx >= canvas_w as i64 {
                continue;
            }
            let s = ((row * edge as i64 + col) * 4) as usize;
            let d = ((cy * canvas_w as i64 + cx) * 4) as usize;
            canvas[d..d + 3].copy_from_slice(&tile[s..s + 3]);
            canvas[d + 3] = ((tile[s + 3] as u16 * alpha as u16) / 255) as u8;
        }
    }
}

/// Put an old picture into a bigger, empty canvas at (dx, dy) pixels (used
/// when a plot grows; the agent fills the new space on its next drawing).
pub fn enlarge(old: &[u8], old_side: usize, new_side: usize, dx: usize, dy: usize) -> Pixels {
    let mut out = vec![0u8; new_side * new_side * 4];
    if old.len() == old_side * old_side * 4 {
        blit(
            &mut out, new_side, new_side, old, old_side, dx as i64, dy as i64, 255,
        );
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    fn rows_of(c: char, side: usize) -> Vec<String> {
        (0..side)
            .map(|_| std::iter::repeat(c).take(side).collect())
            .collect()
    }

    #[test]
    fn palette_round_trip() {
        let rows = rows_of('1', PLOT);
        let rows: Vec<&str> = rows.iter().map(String::as_str).collect();
        let px = pixels_from_palette(&["#000", "#ff8800"], &rows, PLOT).unwrap();
        assert_eq!(&px[0..4], &[255, 136, 0, 255]);
        let png = encode_png(&px, PLOT, PLOT).unwrap();
        let back = decode_png(&png, PLOT).unwrap();
        assert_eq!(px, back);
        let t = thumbnail(&px, PLOT, THUMB_SMALL);
        assert_eq!(t.len(), 4 * 4 * 4);
        assert_eq!(&t[0..4], &[255, 136, 0, 255]);
    }

    #[test]
    fn bigger_plots() {
        let side = PLOT * 2;
        let rows = rows_of('0', side);
        let rows: Vec<&str> = rows.iter().map(String::as_str).collect();
        let px = pixels_from_palette(&["#123456"], &rows, side).unwrap();
        assert_eq!(thumbnail(&px, side, THUMB_MID).len(), 32 * 32 * 4);
        let png = encode_png(&px, side, side).unwrap();
        assert!(decode_png(&png, PLOT).is_err());
        assert_eq!(decode_png(&png, side).unwrap(), px);
        // A 64 picture placed into a 128 canvas at (64, 0).
        let small = vec![255u8; PLOT * PLOT * 4];
        let big = enlarge(&small, PLOT, side, PLOT, 0);
        assert_eq!(big[3], 0);
        assert_eq!(big[(PLOT * 4) + 3], 255);
    }

    #[test]
    fn transparent_and_errors() {
        let rows = rows_of('.', PLOT);
        let rows: Vec<&str> = rows.iter().map(String::as_str).collect();
        let px = pixels_from_palette(&["#fff"], &rows, PLOT).unwrap();
        assert!(px.iter().all(|b| *b == 0));
        assert!(pixels_from_palette(&["#fff"], &rows[..10], PLOT).is_err());
        let bad = rows_of('5', PLOT);
        let bad: Vec<&str> = bad.iter().map(String::as_str).collect();
        assert!(pixels_from_palette(&["#fff"], &bad, PLOT).is_err());
        assert!(parse_color("#zzzzzz").is_err());
        assert_eq!(parse_color("#11223344").unwrap(), [0x11, 0x22, 0x33, 0x44]);
    }

    #[test]
    fn wrong_png_size_refused() {
        let px = vec![255u8; 8 * 8 * 4];
        let png = encode_png(&px, 8, 8).unwrap();
        assert!(decode_png(&png, PLOT).is_err());
        assert!(decode_png(b"not a png", PLOT).is_err());
    }

    #[test]
    fn blit_clips_and_fades() {
        let mut canvas = vec![0u8; 4 * 4 * 4];
        let tile = vec![200u8; 2 * 2 * 4];
        blit(&mut canvas, 4, 4, &tile, 2, -1, 3, 128);
        // Only (0,3) is inside.
        assert_eq!(canvas[(3 * 4) * 4 + 3], 100);
        assert_eq!(canvas.iter().filter(|b| **b != 0).count(), 4);
    }
}
