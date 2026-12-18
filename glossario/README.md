# Glossário do Atende (WhatsApp)

Arquivo: `glossario.json`. É a primeira etapa da leitura das mensagens. A IA (Haiku 5.5) só entra quando o glossário não resolve.

## Ordem de leitura

1. Normaliza o texto (minúsculas, sem acento, sem pontuação, sem palavras vazias).
2. Procura padrões de comando (`padroes`): abrir chamado, status, assumir, resolvido, mudar status.
3. Procura termos (`termos`) para descobrir a categoria.
4. Se faltar dado (solicitante ou descrição), pergunta uma vez, sem IA.
5. Se nada resolver, chama a IA com este arquivo no prompt e pede saída em JSON.

## Ciclo de aprendizado (para remover a API um dia)

De tempos em tempos (semanal, por exemplo):

1. Ler os chamados abertos desde a última rodada, com origem `whatsapp` e a mensagem original.
2. Para cada chamado, ver se o glossário já teria chegado à mesma categoria. Se não, anotar a frase e a categoria final.
3. Frases que apareceram mais de uma vez, ou que a IA acertou e o técnico confirmou, entram em `aprendidos`, para revisão antes de virar termo.
4. Quando a taxa de acerto do glossário passar de um limite combinado (por exemplo, 90% das mensagens de um mês sem IA), a IA deixa de ser chamada e fica só como plano B.

## Regras de segurança

- A categoria precisa estar na lista fixa.
- O solicitante precisa existir em `app_users`, sem ambiguidade.
- Nada que a IA sugerir cria chamado sem passar por essas checagens.

## Estado

- Versão 1, criada em 24/11/2026. Ainda não está ligada ao `whatsapp.php` nem ao `wa_solicitante.php` do servidor.
