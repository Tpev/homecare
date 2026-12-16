# Locally served LoLo fonts

Inter and Source Serif 4 are the existing app typefaces. These normal-style variable fonts retain all upstream glyphs and weight/optical-size axes. They are packaged as WOFF with fontTools without subsetting; the original font names and license files are preserved.

Sources retrieved September 8, 2026:

- [Inter, Google Fonts](https://github.com/google/fonts/tree/main/ofl/inter), `Inter[opsz,wght].ttf`; license: `Inter-OFL.txt`.
- [Source Serif 4, Google Fonts](https://github.com/google/fonts/tree/main/ofl/sourceserif4), `SourceSerif4[opsz,wght].ttf`; license: `SourceSerif4-OFL.txt`.

The app declares these in `resources/css/app.css`. Local font files avoid substituting fallback fonts when the app or screenshot browser cannot reach Google Fonts. Keep the corresponding OFL notices with the distributed fonts.

The English home care assessment uses smaller Latin subsets of the same two variable fonts. Rebuild each from its full WOFF with fontTools, replacing `Inter` with `SourceSerif4` for the second file.

```sh
pyftsubset public/fonts/Inter-Variable.woff --flavor=woff --unicodes=U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0300-036F,U+2000-206F,U+20AC,U+2122,U+2190-2199,U+2212,U+2215,U+FEFF,U+FFFD --output-file=public/fonts/Inter-Assessment.woff
```
