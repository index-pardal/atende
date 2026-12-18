# Como contribuir

Obrigado pelo interesse no Atende!

## Relatar um problema ou sugerir uma ideia

Abra uma [issue](https://github.com/index-pardal/atende/issues) contando:
- o que você fez, o que esperava e o que aconteceu;
- a versão do PHP e do MySQL, se for um problema de instalação;
- um print, se ajudar.

Nunca cole senhas, tokens, o `config.php` ou dados de pessoas reais numa issue.

## Mandar código

1. Faça um fork e crie um branch a partir do `main`.
2. Mantenha o estilo do projeto: PHP puro, sem framework e sem etapa de build. Textos da interface em português do Brasil.
3. Mudanças no banco entram em `db.php`, que atualiza as tabelas sozinho no primeiro acesso. Nunca exija rodar SQL à mão.
4. Teste no `demo.html` e, se mexer no PHP, numa instalação com PHP e MySQL. Se mexer no reconhecimento de pedidos de logoff, rode `php testes/teste-derrubar.php`.
5. Abra o pull request explicando o que mudou e por quê.

Mudanças pequenas e focadas são revisadas mais rápido. Para algo grande, abra uma issue antes para combinar o caminho.

## Segurança

Achou uma falha de segurança? Não abra issue pública: use a aba **Security → Report a vulnerability** do repositório.
