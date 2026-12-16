# Lyn Neovim Plugin (All 8 Languages)

Supports **Lyn PHP (`.lyn`)**, **Lyn Go (`.lyng`)**, **Lyn Rails (`.lynr`)**, **Lyn Perl (`.lynp`)**, **Lyn Python (`.lynpy`)**, **Lyn Java (`.lynj`)**, **Lyn C# (`.lyncs`)**, and **Lyn Zig (`.lynz`)** with filetype detection, Tree-sitter host-language highlighting, and built-in LSP 3.17 auto-attachment.

## Install with `lazy.nvim`

```lua
{
  dir = "/path/to/phpeir/editors/neovim",
  config = function()
    require("lyn").setup({
      -- Optional per-language CLI path overrides:
      servers = {
        lyncs = { cmd = { "/path/to/lyn-cs/bin/lyncs", "lsp" } },
        lynz  = { cmd = { "/path/to/lyn-zig/bin/lynz", "lsp" } },
      },
    })
  end,
}
```
