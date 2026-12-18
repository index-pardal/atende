<?php
declare(strict_types=1);
// Página pública de Política de Privacidade (exigida pela Meta para publicar o app do WhatsApp).
require __DIR__ . '/db.php';
$updated = '17/11/2026';
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Política de Privacidade — Atende</title><style>body{font:16px/1.65 Arial,sans-serif;background:#f4f7f6;color:#17352c;margin:0;padding:28px}main{max-width:760px;margin:auto;background:#fff;border-radius:16px;padding:32px 36px;box-shadow:0 8px 32px #1231}h1{font-size:26px;margin:0 0 6px}h2{font-size:18px;margin:28px 0 8px}p,li{color:#33504a}small{color:#71847e}a{color:#147d61}@media(max-width:600px){body{padding:12px}main{padding:22px 18px}}</style></head><body><main>
<h1>Política de Privacidade</h1><small>Atende — Central de TI · Atualizada em <?= h($updated) ?></small>

<p>O Atende é o sistema interno de chamados de TI da empresa. Esta política explica quais dados pessoais o sistema usa, para quê e como você pode exercer seus direitos, conforme a Lei Geral de Proteção de Dados (Lei 13.709/2018).</p>

<h2>Dados que coletamos</h2>
<ul>
<li><strong>Cadastro:</strong> nome, nome de usuário, e-mail, área ou setor e, para técnicos, o número de WhatsApp.</li>
<li><strong>Chamados:</strong> o que você descreve ao abrir um chamado, os comentários, o histórico de atendimento e os arquivos anexados.</li>
<li><strong>Mensagens de WhatsApp:</strong> as mensagens trocadas com o número do Atende, usadas para registrar respostas, mudanças de status e anexos nos chamados.</li>
<li><strong>Dados técnicos:</strong> registros de acesso e de tentativas de login, usados para segurança.</li>
</ul>

<h2>Para que usamos</h2>
<p>Exclusivamente para registrar, acompanhar e resolver solicitações de suporte de TI; avisar solicitantes e técnicos sobre o andamento dos chamados por e-mail e WhatsApp; gerar relatórios internos de atendimento; e proteger as contas contra acessos indevidos. Não usamos os dados para publicidade nem os vendemos.</p>

<h2>Com quem compartilhamos</h2>
<ul>
<li><strong>Meta (WhatsApp Business Platform):</strong> para entregar e receber as mensagens de WhatsApp dos técnicos.</li>
<li><strong>Provedor de hospedagem e de e-mail:</strong> para manter o sistema no ar e enviar os e-mails de aviso.</li>
</ul>
<p>Cada pessoa vê apenas o que seu perfil permite: colaboradores veem os próprios chamados; a equipe de TI vê os chamados para atendê-los.</p>

<h2>Por quanto tempo guardamos</h2>
<p>Enquanto a conta estiver ativa e pelo tempo necessário para o histórico de atendimento e obrigações legais da empresa. Contas desativadas e chamados podem ser excluídos pelos administradores.</p>

<h2>Seus direitos</h2>
<p>Você pode pedir acesso, correção ou exclusão dos seus dados, ou deixar de receber avisos pelo WhatsApp, falando com a equipe de TI da empresa ou com o administrador do sistema. A senha pode ser alterada a qualquer momento em “Alterar senha”.</p>

<h2>Segurança</h2>
<p>O acesso é feito por HTTPS, as senhas são guardadas de forma criptografada, os anexos ficam em uma pasta protegida e só são entregues a quem tem permissão no chamado.</p>

<p><a href="login.php">Voltar ao Atende</a></p>
</main></body></html>
