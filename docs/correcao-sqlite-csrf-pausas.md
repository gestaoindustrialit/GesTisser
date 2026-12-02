# Correção do login, da navegação e das pausas

O pacote `GesTisser-correcao-SQLite-CSRF-pausas.zip` contém oito ficheiros PHP. A correção fecha cursores SQLite antes das escritas, coordena os backups agendados, reabre o formulário de entrada quando o token CSRF expira e torna visível a janela de edição de pausas e paragens.

## Aplicação

1. Guarde uma cópia dos ficheiros atuais.
2. Extraia o ZIP sobre a pasta `gestisser` no alojamento, mantendo as subpastas.
3. Confirme o login por palavra-passe e PIN, a navegação em RH e a abertura e gravação de uma pausa.

## Validação

Em PHP 7.0.33 passaram 111 testes. Num ensaio local, 36 execuções concorrentes terminaram sem erros de bloqueio após a correção. A abertura e gravação da edição foram verificadas no Chromium.

SHA-256 do ZIP validado:

```
503ce5709412910da68d5c7f40be696799a9e63eba5b356f7cd865725c1a1e78
```
