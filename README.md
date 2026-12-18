# Atende: central de chamados de TI

**Helpdesk gratuito e open source para a equipe de TI de empresas pequenas e médias.** Os colaboradores abrem chamados pelo site ou pelo WhatsApp, e os técnicos atendem pelo painel ou pelo celular. O Atende também derruba sozinho sessões travadas no servidor remoto (RDS/RemoteApp).

Roda em qualquer hospedagem com PHP e MySQL, sem framework e sem etapa de build.

**[▶ Testar a demonstração online](https://index-pardal.github.io/atende/demo.html)**: abre no navegador, sem cadastro. Para trocar de perfil (colaborador, técnico ou administrador), clique no cartão com o nome no rodapé da barra lateral.

![Visão geral do técnico](docs/img/tecnico.jpg)

## Por que existe

Nasceu na TI de uma empresa com várias unidades e uma equipe pequena. Ferramentas grandes de helpdesk eram caras ou complexas demais, e os pedidos chegavam soltos pelo WhatsApp, sem registro nem prazo. O Atende junta tudo num lugar: cada pedido vira um chamado numerado, com prazo (SLA), histórico e relatório. E o problema mais comum do dia a dia, "o sistema travou", se resolve com uma mensagem.

Está em uso real desde 2026.

## O que ele faz

**Chamados**
- Abertura pelo site (computador ou celular, instalável como app) e pelo WhatsApp, com fotos.
- Número curto e sequencial (0001, 0002…), busca pelo número, anexos de até 2 MB.
- Status, prioridade por categoria, técnico responsável, notas internas e histórico completo.
- Comunicados da TI com nível de impacto (baixo, moderado, alto).

**SLA e relatórios**
- Prazos de primeira resposta e de solução por prioridade e categoria.
- O prazo pausa em "Aguardando colaborador" (configurável).
- Relatórios de chamados abertos e resolvidos, tempo médio, porcentagem dentro do SLA, gráfico mensal e exportação em CSV.

**WhatsApp (API oficial da Meta)**
- O técnico recebe aviso de chamado novo e atende pelo celular, com botões (Assumir, Responder, Resolver) ou comandos (`fila`, `0012 assumir`, `0012 resolvido: …`).
- O colaborador abre e acompanha os próprios chamados pelo mesmo número.
- Usa a Meta Cloud API, sem automatizar o WhatsApp Web.
- Opcional: com uma chave da API da Anthropic, mensagens livres dos técnicos são entendidas por IA (modelo Claude Haiku). Nesse caso, o texto dessas mensagens é enviado à Anthropic.

**Derrubar sessão travada no RDS**
- O técnico manda *derrube o joao.silva*, ou o colaborador manda *me derruba*, e um agente na rede interna faz o logoff em segundos.
- Precisa do agente PowerShell instalado num servidor da rede interna. O site não precisa alcançar essa rede, porque o agente só faz conexões de saída.

**Contas e segurança**
- Perfis de colaborador, técnico e administrador.
- Cadastro pelo site com aprovação, ou automático para domínios de e-mail liberados.
- Bloqueio após senhas erradas, redefinição por e-mail, senhas guardadas só como hash.

| Colaborador | Detalhe do chamado | Relatórios |
|---|---|---|
| ![Colaborador](docs/img/colaborador.jpg) | ![Chamado](docs/img/chamado.jpg) | ![Relatórios](docs/img/relatorios.jpg) |

## Instalação rápida

Requisitos: PHP 8 com PDO MySQL e um banco MySQL ou MariaDB. Qualquer hospedagem com cPanel serve.

1. Baixe o código e copie `config.example.php` para `config.php`. Preencha os dados do banco e uma `setup_key` longa.
2. Envie os arquivos para a pasta do site.
3. Acesse `https://seu-site/setup.php` e crie o administrador. Depois apague o `setup.php`, ou deixe que ele se apague no próximo acesso.
4. Entre por `login.php`. As tabelas do banco são criadas e atualizadas sozinhas.

WhatsApp, e-mail e o agente do RDS são opcionais. O passo a passo de cada um está no **[Manual](docs/MANUAL.md)**.

Para ver só as telas, sem instalar nada, abra o `demo.html` no navegador. A demonstração guarda os dados no próprio navegador.

## Próximos passos

Ideias para as próximas versões. Sugestões são bem-vindas nas [issues](https://github.com/index-pardal/atende/issues).

- SLA com horário de expediente e feriados (hoje conta horas corridas).
- Equipes separadas, com cada técnico vendo só a fila da sua equipe.
- Login com a conta da empresa (Active Directory, Microsoft ou Google).
- Instalação com Docker.
- Base de conhecimento com as soluções dos chamados resolvidos.
- Tradução para inglês e espanhol.

## Como contribuir

Toda ajuda conta: relatar um bug, sugerir uma ideia, melhorar o texto ou mandar código. Veja o [CONTRIBUTING.md](CONTRIBUTING.md).

## Estrutura

| Caminho | O que é |
|---|---|
| `demo.html`, `app.js`, `styles.css` | Interface (a mesma da demonstração e do painel real) |
| `app.php`, `api.php`, `tickets.php`, `db.php` | Painel, API e banco |
| `whatsapp.php`, `wa*.php` | Integração com o WhatsApp |
| `rds.php`, `rds_agente.php`, `agente-rds/` | Derrubar sessão no RDS e o agente PowerShell |
| `usuarios.php` | Administração: usuários, e-mail, WhatsApp e RDS |
| `testes/` | Testes |
| `docs/` | Manual e imagens |

## Licença

[MIT](LICENSE): use, modifique e distribua à vontade, inclusive em empresas.
