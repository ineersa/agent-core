---
builtin: true
description: Read when changing the Hatfield terminal theme, listing bundled themes, or creating or troubleshooting a custom theme YAML file.
---

# Themes

Hatfield's terminal colours come from a theme: a YAML file that maps colour tokens to colours.

## Select a theme

Set `tui.theme` to a theme id in `~/.hatfield/settings.yaml` or `<project>/.hatfield/settings.yaml`:

```yaml
tui:
  theme: nord
```

You can also open `hatfield setup`, choose the **Settings** tab and set `tui.theme`. Its choices are the ids Hatfield has loaded. Themes are read at startup, so restart Hatfield or run `/reload` to apply a change. `/reload` is refused while a run is active.

Bundled ids (the default is `cyberpunk`):

- `cyberpunk`
- `catppuccin-mocha`
- `gruvbox-dark`
- `nord`
- `oh-p-dark`
- `tokyo-night`

Each bundled file lives in `config/themes/` and its id is the `name:` field inside it, not the file name.

## Where custom themes are read

`tui.theme_paths` is a list of directories. The default is the bundled `config/themes` directory, then `.hatfield/themes` (relative to the working directory), then `~/.hatfield/themes`. A `theme_paths` list in a settings file replaces the default list. Relative entries resolve against the working directory.

- Only files ending in `.yaml` or `.yml` are read.
- A theme is identified by the `name:` field inside the file. The file name does not matter.
- When two files have the same `name:`, the one registered first wins. The other is reported as a conflict in the loaded-resources block.
- The bundled directory is always read last, so it only supplies ids that no other directory defines.

Because the default list starts with the bundled directory, a custom file that reuses a bundled id does not replace the bundled theme. Either give your theme a new name, or set `tui.theme_paths` to your own directories only. The bundled directory is still read last, so it fills only the gaps.

```yaml
tui:
  theme_paths:
    - ~/.hatfield/themes
    - .hatfield/themes
```

## File format

```yaml
name: my-theme
vars:
  night: "#1a1b26"
colors:
  accent: "#7aa2f7"
  muted: night
  text: ""
```

- `name` is the theme id. Without it the theme is registered as `unnamed`.
- `vars` defines named colours you can reuse.
- Each `colors` value is one of: a hex colour such as `"#7aa2f7"`, the name of a `vars` entry, the name of another colour token, or `""` for the terminal's default colour.

To start a theme, copy a bundled file from `config/themes/`, change `name:`, and edit the colours.

## Colour tokens

Each token below is a key under `colors:`. A token you omit, or leave empty, renders in the terminal's default foreground colour.

`text`, `muted`, `dim`, `accent`, `success`, `warning`, `error`, `header`, `footer`, `separator`, `border`, `border_accent`, `border_muted`, `prompt`, `user_message`, `assistant_message`, `system_message`, `user_message_bg`, `tool`, `tool_title`, `tool_output`, `tool_pending_bg`, `tool_success_bg`, `tool_error_bg`, `tool_argument_key`, `tool_argument_value`, `skill`, `diff_added`, `diff_removed`, `diff_context`, `markdown_heading`, `markdown_link`, `markdown_link_url`, `markdown_code`, `markdown_code_block`, `markdown_code_block_border`, `markdown_quote`, `markdown_quote_border`, `markdown_hr`, `markdown_list_bullet`, `syntax_comment`, `syntax_keyword`, `syntax_function`, `syntax_variable`, `syntax_string`, `syntax_number`, `syntax_type`, `syntax_operator`, `syntax_punctuation`, `working`, `thinking_text`, `thinking_off`, `thinking_minimal`, `thinking_low`, `thinking_medium`, `thinking_high`, `thinking_xhigh`, `thinking_max`, `bash_mode`

## Troubleshooting

- **Your theme does not appear.** Check that its directory is in `tui.theme_paths`, that the file ends in `.yaml` or `.yml`, and that its `name:` is set. A file that cannot be parsed is skipped, and a warning is written to the log.
- **A bundled theme still wins.** See the name clash rule in [Where custom themes are read](#where-custom-themes-are-read).
- **Hatfield does not start and names available themes.** `tui.theme` names an id that no loaded file defines. Set it to one of the ids listed in the error, or add the missing file.
- **A colour is ignored.** A value that is not a string, a malformed hex colour, or an unknown name is dropped. Hatfield logs a `tui.theme.invalid_color` warning with the file and key, and that token renders unstyled.
- **Check what loaded.** The startup loaded-resources block, when it is shown, has a **Themes** section. Press Ctrl+R to expand its source paths. Name clashes are listed there too.
