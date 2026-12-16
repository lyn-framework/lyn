-- Neovim LSP 3.17 plugin for all 8 Lyn ecosystem languages:
-- .lyn (PHP), .lyng (Go), .lynr (Rails), .lynp (Perl),
-- .lynpy (Python), .lynj (Java), .lyncs (C#), .lynz (Zig)
local M = {}

M.servers = {
  lyn = {
    cmd = { 'php', 'vendor/bin/lyn', 'lsp' },
    fallback_cmd = { 'lyn', 'lsp' },
    filetypes = { 'lyn' },
    root_markers = { 'lyn.json', 'composer.json', '.git' },
    treesitter = 'php',
  },
  lyng = {
    cmd = { 'lyn', 'lsp' },
    filetypes = { 'lyng' },
    root_markers = { 'lyn.json', 'go.mod', '.git' },
    treesitter = 'go',
  },
  lynr = {
    cmd = { 'lynr', 'lsp' },
    filetypes = { 'lynr' },
    root_markers = { 'lyn.json', 'Gemfile', '.git' },
    treesitter = 'ruby',
  },
  lynp = {
    cmd = { 'lynp', 'lsp' },
    filetypes = { 'lynp' },
    root_markers = { 'lyn.json', 'Makefile.PL', '.git' },
    treesitter = 'perl',
  },
  lynpy = {
    cmd = { 'lynpy', 'lsp' },
    filetypes = { 'lynpy' },
    root_markers = { 'lyn.json', 'pyproject.toml', '.git' },
    treesitter = 'python',
  },
  lynj = {
    cmd = { 'lynj', 'lsp' },
    filetypes = { 'lynj' },
    root_markers = { 'lyn.json', 'pom.xml', '.git' },
    treesitter = 'java',
  },
  lyncs = {
    cmd = { 'lyncs', 'lsp' },
    filetypes = { 'lyncs' },
    root_markers = { 'lyn.json', '*.csproj', '*.slnx', '.git' },
    treesitter = 'c_sharp',
  },
  lynl = {
    cmd = { 'lynlua', 'lsp' },
    filetypes = { 'lynl' },
    root_markers = { 'lyn.json', '.git' },
    treesitter = 'lua',
  },
  lynz = {
    cmd = { 'lynz', 'lsp' },
    filetypes = { 'lynz' },
    root_markers = { 'lyn.json', 'build.zig', '.git' },
    treesitter = 'zig',
  },
}

function M.setup(opts)
  opts = opts or {}
  local overrides = opts.servers or {}

  -- Register Tree-sitter base language highlighting when nvim-treesitter is installed
  if vim.treesitter and vim.treesitter.language and vim.treesitter.language.register then
    for ft, spec in pairs(M.servers) do
      pcall(vim.treesitter.language.register, spec.treesitter, ft)
    end
  end

  for name, defaults in pairs(M.servers) do
    local cfg = vim.tbl_deep_extend('force', {}, defaults, overrides[name] or {})
    if cfg.enabled ~= false then
      if vim.lsp and vim.lsp.config and vim.lsp.enable then
        -- Neovim 0.11+ native vim.lsp.config
        vim.lsp.config(name, {
          cmd = cfg.cmd,
          filetypes = cfg.filetypes,
          root_markers = cfg.root_markers,
        })
        vim.lsp.enable(name)
      else
        -- Neovim 0.9 / 0.10 fallback via vim.lsp.start
        vim.api.nvim_create_autocmd('FileType', {
          pattern = cfg.filetypes,
          callback = function(ev)
            local root = vim.fs.root(ev.buf, cfg.root_markers) or vim.fn.getcwd()
            vim.lsp.start({
              name = name .. '-lsp',
              cmd = cfg.cmd,
              root_dir = root,
            })
          end,
        })
      end
    end
  end
end

return M
