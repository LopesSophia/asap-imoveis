<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('titulo', 'ASAP')</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: #f3f4f6; color: #1f2937; }
        .caixa { max-width: 400px; margin: 10vh auto; background: #fff; border: 1px solid #d1d5db; border-radius: 10px; padding: 28px; }
        .largo { max-width: 1100px; margin: 32px auto; padding: 0 16px; }
        h1 { font-size: 1.35rem; margin: 0 0 18px; }
        h2 { font-size: 1.05rem; margin: 28px 0 10px; }
        label { display: block; font-size: .9rem; margin: 12px 0 4px; }
        input[type=email], input[type=password] { width: 100%; padding: 9px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 1rem; }
        button { cursor: pointer; border: 0; border-radius: 6px; padding: 8px 14px; font-size: .9rem; background: #2563eb; color: #fff; }
        button.secundario { background: #e5e7eb; color: #1f2937; }
        button.perigo { background: #dc2626; }
        .bloco { width: 100%; margin-top: 18px; padding: 10px; font-size: 1rem; }
        .erro { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; padding: 10px 12px; border-radius: 6px; margin-bottom: 12px; }
        .ok { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; padding: 10px 12px; border-radius: 6px; margin-bottom: 12px; }
        .aviso { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; padding: 14px; border-radius: 6px; }
        table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #d1d5db; }
        th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #e5e7eb; font-size: .9rem; vertical-align: top; }
        th { background: #f9fafb; font-weight: 600; }
        code { font-size: .95rem; background: #f3f4f6; padding: 1px 5px; border-radius: 4px; }
        .acoes form { display: inline-block; margin: 0 4px 4px 0; }
        .suave { color: #6b7280; font-size: .85rem; }
        .topo { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        input[type=text], select { width: 100%; padding: 9px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 1rem; background: #fff; }
        .barra-admin { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 18px; }
        .botao { display: inline-block; text-decoration: none; border-radius: 6px; padding: 8px 14px; font-size: .9rem; background: #2563eb; color: #fff; border: 0; cursor: pointer; }
        .botao.laranja { background: #ea580c; }
        .opcoes label { display: flex; gap: 8px; align-items: center; margin: 6px 0; font-size: 1rem; }
        .campo-senha { display: flex; gap: 6px; align-items: stretch; }
        .campo-senha input { flex: 1; min-width: 0; }
        button.alternar-senha { background: #e5e7eb; color: #1f2937; white-space: nowrap; padding: 8px 10px; font-size: .85rem; }
        .radio-bloco { display: flex; gap: 8px; align-items: flex-start; margin: 8px 0; font-size: 1rem; }
        .radio-bloco input { margin-top: 4px; }
        .selo { display: inline-block; font-size: .75rem; padding: 2px 8px; border-radius: 999px; background: #e5e7eb; color: #374151; }
        .selo.verde { background: #dcfce7; color: #166534; }
        .selo.laranja { background: #ffedd5; color: #9a3412; }
        .selo.cinza { background: #f3f4f6; color: #6b7280; }
        .credenciais { background: #f9fafb; border: 1px solid #d1d5db; border-radius: 6px; padding: 12px; font-family: Consolas, monospace; font-size: 1rem; white-space: pre-wrap; word-break: break-all; }
    </style>
</head>
<body>
@yield('conteudo')
</body>
</html>
