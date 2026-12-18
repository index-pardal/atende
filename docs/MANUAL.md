# Manual do Atende

Guia completo de instalação, configuração e funcionamento. Para a visão geral, veja o [README](../README.md).

Aplicação demonstrativa de registro e acompanhamento de chamados. A demonstração estática abre sem instalação; o login PHP/MySQL requer hospedagem com PHP e banco MySQL configurados.

## Login e painel conectado ao MySQL

O projeto inclui autenticação PHP/MySQL. Cada pessoa entra com **e-mail ou nome de usuário** e senha.

**Contas**
- **Cadastro pelo site:** em `cadastro.php` (link “Criar minha conta” no login), a pessoa informa nome, e-mail, área e senha. O cadastro fica pendente até um administrador aprovar em **Usuários e equipes → Cadastros aguardando aprovação**, onde também escolhe o perfil. Os administradores com e-mail recebem um aviso a cada cadastro novo, e a pessoa recebe um e-mail quando é aprovada. O cadastro pelo site pode ser desligado em “E-mail e cadastro pelo site”.
  - O formulário tem o campo **WhatsApp** (opcional), com o destaque “Abra chamados pelo WhatsApp”.
  - **Domínios liberados sem aprovação** (começa vazio, editável em “E-mail e cadastro pelo site”): quem se cadastra com esse e-mail recebe um link (`confirmar-email.php`, vale 24 h). Ao abrir o link e digitar a senha escolhida no cadastro, a conta é ativada como Colaborador, sem passar pelo administrador. A senha é exigida para que ninguém ative uma conta em nome de outra pessoa. Se o endereço do site não estiver gravado, ou a lista de domínios estiver vazia, todo cadastro volta para a aprovação manual.
- **Contas manuais** (para quem não tem e-mail): o administrador cria em **Usuários e equipes**. Contas de colaborador usam a senha padrão compartilhada, e ninguém é obrigado a trocá-la; quem quiser troca em **Alterar senha**.
- **Técnicos e administradores** não podem usar a senha padrão, porque veem todos os chamados e podem derrubar sessões. No primeiro acesso com ela, o sistema pede uma senha própria com pelo menos 8 caracteres.
- **Esqueci minha senha** (`esqueci-senha.php`): envia um link que vale por 1 hora para o e-mail da conta. Quem não tem e-mail pede a redefinição ao administrador (botão Editar).
- Depois de 5 senhas erradas seguidas, o login daquela conta fica bloqueado por 15 minutos. Também há limite por endereço de rede.

**E-mails** saem pelo servidor da hospedagem (função `mail` do PHP). Em **Usuários e equipes → E-mail e cadastro pelo site** ficam o endereço do site usado nos links, o remetente e um botão de e-mail de teste. Avisos enviados:
- ao solicitante: chamado recebido, mudança de status e novas respostas da TI;
- ao técnico: chamado atribuído a ele e novas respostas do solicitante;
- opcional, em Configurações: todos os técnicos a cada chamado novo.

**Instalação nova**
1. Copie `config.example.php` para `config.php` e preencha os dados do MySQL do cPanel e uma `setup_key` longa. Não compartilhe `config.php`.
2. Envie `config.php` (só para a hospedagem) e os arquivos do pacote para a mesma pasta do site.
3. Acesse `https://seu-dominio/setup.php` e crie o administrador inicial. Depois disso, o `setup.php` se apaga sozinho.
4. Entre por `login.php`, cadastre seu e-mail em Usuários e equipes, defina a senha padrão e envie o e-mail de teste.

**Atualização** de uma instalação existente: envie os arquivos do pacote por cima dos antigos. O banco é atualizado sozinho no primeiro acesso.

O painel (`app.php`) lê e grava no MySQL. Cada alteração envia ao servidor **só o chamado modificado**. Se outra pessoa mudou o mesmo campo nesse meio-tempo, o painel avisa, mostra a versão atual e mantém o comentário digitado. Comentários de pessoas diferentes nunca se sobrescrevem. O painel busca novidades a cada minuto (exceto enquanto alguém está digitando ou com um chamado aberto), e técnicos veem um aviso quando chega chamado novo.

**Relatórios** (técnicos e administradores): chamados abertos e resolvidos, tempo médio de solução e de primeira resposta, porcentagem dentro do SLA, gráfico mensal, tabelas por categoria e por técnico e exportação em CSV para Excel.

O `.htaccess` força HTTPS. Se o site parar de abrir depois do envio, o certificado SSL ainda não está ativo: apague o bloco indicado no arquivo.

## Executar

Para testar o painel de demonstração local, abra `demo.html` em um navegador. O login e o painel conectado precisam de uma hospedagem com PHP e MySQL; o servidor HTTP simples do Python não executa PHP.

## Perfis de demonstração

O seletor de perfil fica no rodapé da barra lateral; clique no cartão com nome e papel para trocar de usuário.

- Marina Costa e Rafael Nunes: colaboradores.
- Caio Martins e Luana Ferreira: técnicos de TI.
- Ana Ribeiro: administradora.

A demonstração em `demo.html` usa `localStorage` do navegador (`atende-ti-v1`). Os dados reais em `app.php` ficam no banco MySQL e começam vazios; chamados de demonstração não são copiados automaticamente.

Na fila, chamados resolvidos ficam ocultos por padrão. Para consultá-los, escolha “Resolvido” no filtro de status. Técnicos e administradores têm **Minha fila**, que mostra apenas chamados atribuídos a eles. Na fila e na visão geral da equipe, chamados novos aparecem primeiro, do mais recente ao mais antigo; os demais continuam priorizados por SLA e prioridade.

Ao abrir um chamado, a prioridade inicial vem da categoria. O administrador define esse padrão em **Configurações**; colaboradores e técnicos não escolhem prioridade no formulário de abertura. Técnicos podem reavaliar e alterar a prioridade nos detalhes do chamado, e a mudança fica registrada no histórico.

Administradores publicam, editam e arquivam comunicados na aba **Comunicados**. Ao criar ou editar um aviso, podem definir o impacto como baixo (verde), moderado (amarelo) ou alto (vermelho). Comunicados publicados aparecem discretamente na visão geral do colaborador e com destaque antes do formulário de abertura. Os avisos ficam no mesmo armazenamento local da demonstração.

## Como funciona o SLA

- Prazos de primeira resposta e resolução são definidos por prioridade, com prazos configuráveis por categoria e prioridade.
- Os relógios usam horas corridas; não há calendário de expediente, feriados ou fusos por equipe.
- Na configuração inicial de demonstração, a resolução pausa em “Aguardando colaborador” e continua contando em “Aguardando terceiro”. O administrador pode mudar ambas as regras. A primeira resposta não pausa.
- Cada troca de status é registrada no histórico para permitir calcular os intervalos de espera.

## Limitações desta demonstração

Os perfis servem para explorar as telas, não são uma barreira de segurança. Não há autenticação, servidor, armazenamento compartilhado, antivírus de anexos, envio real de notificações ou integração com identidade corporativa. Na demonstração estática, anexos armazenam apenas nome, tipo e tamanho; o arquivo não é enviado ou guardado. Para uso real, implemente backend com autorização por usuário no servidor, banco de dados, armazenamento seguro de arquivos e autenticação corporativa.


## Limitações desta integração

- Anexos de imagem, PDF, Word, Excel e TXT são enviados à pasta `private_uploads` ao lado dos arquivos PHP, limitados a 2 MB por arquivo e servidos apenas por usuários autorizados. O MySQL guarda nome, tipo, tamanho e vínculo com o chamado. Arquivos antigos que guardaram apenas o nome precisam ser enviados novamente pelo detalhe do chamado existente. A pasta permanece vazia depois da exclusão dos arquivos; backups da hospedagem seguem a retenção definida pela hospedagem.
- Técnicos têm acesso à fila completa; não há separação de equipes no servidor.
- O SLA usa as regras de horas corridas descritas acima.
- Antes de usar com dados reais, envie os arquivos atualizados e confirme no site que login, criação de chamado e acesso por perfis funcionam. Não envie `config.php` a terceiros; ele não deve entrar no pacote.

- Cada chamado recebe um número curto e sequencial (0001, 0002, 0003...). Os chamados existentes são numerados na ordem de criação na primeira abertura após a atualização. O número aparece nos detalhes e pode ser pesquisado pela barra superior. Administradores podem excluir um chamado específico pelos detalhes ou apagar todos os chamados e anexos em Usuários e equipes. As exclusões são permanentes; a limpeza total exige digitar “APAGAR TODOS”. Contas, comunicados e regras de configuração são preservados.

## WhatsApp dos técnicos (fase 1)

Os técnicos recebem avisos de chamados no WhatsApp e atendem pelo celular. A integração usa a **plataforma oficial do WhatsApp (Meta Cloud API)**; nenhum programa que imite o WhatsApp Web é usado.

**O que o técnico recebe e faz pelo WhatsApp**
- Aviso de chamado novo e de chamado atribuído a ele, e as respostas do solicitante nos chamados dele.
- Botões **Assumir**, **Responder**, **Resolver** e **Mudar status** em cada aviso.
- Comandos de texto: `fila`, `novos`, `0012`, `0012 assumir`, `0012 sua resposta`, `0012 interno: nota`, `0012 resolvido: solução`, `0012 status aguardando terceiro`, `ajuda`.
- Responder direto a uma mensagem de chamado (arrastar para o lado ou "Responder") vira comentário naquele chamado.
- Fotos e documentos enviados respondendo ao chamado, ou com o número na legenda, viram anexos (até 5 MB).
- Tudo aparece na hora no painel e gera os mesmos e-mails para o solicitante.

## WhatsApp dos colaboradores (fase 2, etapa 1)

Quem tem conta de **Colaborador** com WhatsApp cadastrado abre e acompanha os próprios chamados pelo mesmo número do Atende. A opção fica em **Usuários e equipes → WhatsApp → Colaboradores podem abrir e acompanhar chamados pelo WhatsApp**.

**Abrir chamado**
1. A pessoa descreve o problema numa mensagem (ou toca em **Abrir chamado**, ou manda uma foto com legenda).
2. Escolhe o tipo numa lista. As opções são as mesmas categorias do site.
3. Informa o local. O setor da conta aparece como botão.
4. Confere o resumo e toca em **Confirmar**.

Fotos enviadas durante esses passos vão como anexo, até 5 por chamado. O título sai da primeira frase da descrição, e a prioridade segue a regra da categoria. Os técnicos são avisados como em qualquer chamado novo. **cancelar** desiste a qualquer momento, e o rascunho vale por 1 hora.

**Acompanhar**
- **meus chamados** lista os chamados em aberto e os últimos resolvidos.
- Responder à mensagem do chamado vira comentário. Uma foto enviada assim vira anexo.
- As respostas públicas do técnico, as mudanças de status e a solução chegam no WhatsApp. Notas internas não chegam.
- Fora das 24 horas vai o mesmo modelo `atende_aviso` dos técnicos. Tocar em **Abrir** mostra o chamado. Não é preciso criar outro modelo.
- Quem desmarcar "Receber avisos de chamados no WhatsApp" na conta continua recebendo os avisos por e-mail.

**Número não cadastrado** recebe o link de `cadastro.php` (se o cadastro pelo site estiver ligado).

Um colaborador só vê, comenta e anexa nos **próprios** chamados.

**Regra das 24 horas do WhatsApp:** se o técnico conversou com o número do Atende nas últimas 24 horas, o aviso chega completo, com botões. Se não, o WhatsApp só permite enviar um **modelo aprovado**. O site manda o modelo `atende_aviso`, com o botão **Abrir**; quando o técnico toca nele, a conversa reabre e chegam os detalhes com botões.

### Passo a passo na Meta (número de teste gratuito)
1. Acesse **developers.facebook.com**, entre com sua conta do Facebook e clique em **Meus aplicativos → Criar aplicativo**. Escolha o caso de uso **"Conectar-se com clientes pelo WhatsApp"** (ou tipo **Empresa**) e vincule ou crie um **portfólio empresarial** (Meta Business).
2. No painel do aplicativo, abra **WhatsApp → Configuração da API** (API Setup). Ali a Meta já fornece de graça:
   - um **número de teste** (campo "De");
   - a **Identificação do número de telefone** (Phone number ID);
   - um **token de acesso temporário** (vale 24 horas, só para os primeiros testes).
3. No campo **"Para"**, adicione o celular de cada técnico que vai testar (até 5 números). Cada um recebe um código no WhatsApp para confirmar.
4. Em **Configurações do app → Básico**, copie a **Chave secreta do aplicativo** (App secret).
5. No site, em **Usuários e equipes → WhatsApp dos técnicos**: marque **Ativar**, cole o Phone number ID, o token e a chave secreta e salve. Cadastre o WhatsApp de cada técnico em **Editar**.
6. No painel da Meta, em **WhatsApp → Configuração → Webhook**, cole a **URL de retorno** e o **Token de verificação** que aparecem no site e clique em **Verificar e salvar**. Em **Campos do webhook**, assine **messages**.
7. Crie o modelo de aviso em **WhatsApp Manager → Modelos de mensagem → Criar modelo**:
   - Categoria: **Utilidade** · Nome: `atende_aviso` · Idioma: **Português (BR)**
   - Corpo: `Atende — Central de TI` (linha em branco) `Chamado {{1}}: {{2}}` (linha em branco) `Toque em Abrir para ver os detalhes e responder.`
   - Exemplos: `{{1}}` = `0012`, `{{2}}` = `Novo chamado aberto por Maria — Impressora não liga`
   - Botão: **Resposta rápida** com o texto `Abrir`
   A aprovação costuma sair em minutos. Enquanto isso, o técnico pode mandar **oi** para o número de teste: a conversa abre por 24 horas e os avisos chegam completos, sem precisar do modelo.
8. Clique em **Enviar mensagem de teste para o meu WhatsApp** (o seu celular precisa estar na sua conta e na lista "Para").

**Token permanente:** o token temporário expira em 24 horas. Para uso contínuo, em **Configurações do negócio → Usuários do sistema**, crie um usuário do sistema (Administrador), atribua a ele o aplicativo e a conta do WhatsApp, e gere um token com as permissões `whatsapp_business_messaging` e `whatsapp_business_management`, sem validade. Cole esse token no site.

**Número definitivo:** quando sair do teste, adicione em **WhatsApp → Configuração da API → Adicionar número** um número só para o Atende (chip ou fixo que receba SMS ou ligação, e que não esteja no WhatsApp comum). Depois disso, a Meta pede a verificação da empresa e o cadastro de uma forma de pagamento. Respostas dentro das 24 horas não são cobradas; modelos de utilidade custam centavos cada.

**Se a "Última mensagem recebida" não mudar:** o firewall da hospedagem (ModSecurity) pode estar bloqueando a Meta. Peça ao suporte da hospedagem para liberar o endereço `whatsapp.php` para os servidores da Meta.

**Servidor interno:** a Meta precisa alcançar o `whatsapp.php` pela internet, com HTTPS. Em uma migração para servidor interno, esse endereço precisa continuar público (por exemplo, por um proxy reverso).

## Derrubar sessão do sistema remoto (RDS/RemoteApp)

Quando o ERP ou outro RemoteApp trava, a solução é fazer o logoff da pessoa no servidor. O Atende faz isso sozinho:

- **Técnico** (WhatsApp ou chamado aberto no painel): *derrube o joao.silva*, *derraba o x.y*, *fazer logoff do usuário x.y*. O Atende abre o chamado em nome da pessoa (se ela tiver conta), derruba e responde em segundos.
- **Colaborador** (WhatsApp): *me derruba*, *derrubar meu usuário*. O robô mostra o login, avisa que o que não foi salvo se perde e pede confirmação. Pelo painel, um chamado com "derrubar meu usuário" também derruba. O colaborador só derruba a **própria** sessão (no máximo 3 vezes por hora); se pedir de outra pessoa, vira um chamado comum para a TI.
- Relatos como "derrubei" ou "caiu" não disparam nada. Usuários protegidos (administrador, contas svc… e a lista em Configurações) nunca são derrubados automaticamente.
- Deu certo ou não havia sessão aberta: o chamado é resolvido sozinho. Deu erro, ou o agente não respondeu em 3 minutos: o chamado fica aberto, com uma nota interna, e os técnicos são avisados.
- O login de rede de cada pessoa é o começo do e-mail da empresa (joao.silva@exemplo.com.br → joao.silva).

**Como funciona:** o site (na hospedagem) não alcança a rede interna. Ele só guarda o pedido numa fila. O **agente** (`agente-rds/agente-rds.ps1`), instalado no servidor do agente como tarefa agendada "Atende - Agente RDS", busca a fila a cada 10 s em `rds_agente.php` (só conexões de saída), roda `quser` + `logoff` nos hosts listados em `config.json` por PowerShell Remoting e devolve o resultado.

**Instalação**
1. Envie os arquivos do pacote ao site. Em **Usuários e equipes → Derrubar sessão do sistema remoto**, marque *Ligado*, salve e clique em **Gerar token do agente** (copie o token; ele só aparece uma vez).
2. No servidor do agente, abra o PowerShell como administrador e rode `powershell -ExecutionPolicy Bypass -File C:\AtendeAgente\instalar.ps1`. Ele pede o token e a senha da conta que vai rodar a tarefa (padrão EMPRESA\Administrador; o ideal é uma conta de serviço com permissão só nos hosts do RDS).
3. Na mesma tela do Atende deve aparecer 🟢 *Agente conectado*. O log fica em `C:\AtendeAgente\agente-rds.log`.

Para trocar os hosts ou o intervalo, edite `C:\AtendeAgente\config.json` e reinicie a tarefa.

## Ferramentas de TI

Na visão geral, técnicos e administradores têm o botão **Ferramentas de TI** (ao lado de "Ver fila"), com o download do app de computador do Inventário (Controle de IPs).
- O download passa por `ferramenta.php`, que exige login de técnico ou administrador. Colaborador recebe 403.
- Os programas ficam em `private_ferramentas/` (o `.htaccess` dela bloqueia o acesso direto). Os `.exe` não vão para o Git.
- O arquivo pode estar inteiro (`Inventario.exe`) ou em partes (`Inventario.exe.parte1`, `.parte2`...), porque o envio pelo Chrome aceita até 10 MB por arquivo. O download junta as partes. Para atualizar, troque as partes, ou apague-as e envie o `.exe` inteiro pelo WebFTP.
- O `.exe` é gerado no projeto do inventário por `desktop\gerar_exe.ps1`.
- Ao lado, o botão **Servidor** (`ferramenta.php?f=servidor`) baixa `Atalho-Inventario-Servidor.cmd`, gerado no próprio PHP (nada em `private_ferramentas/`). Ao abrir, ele cria na área de trabalho o atalho `Inventario servidor.url` para http://SERVIDOR:8080/inventario, sem precisar do RDP.

