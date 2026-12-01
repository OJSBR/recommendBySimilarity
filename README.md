# Recommend Similar Articles — OJS plugin

[![OJS](https://img.shields.io/badge/OJS-3.5-brightgreen)](https://pkp.sfu.ca/ojs/)
[![Version](https://img.shields.io/badge/version-2.1.0.3-blue)](version.xml)
[![License](https://img.shields.io/badge/license-GPL--3.0-lightgrey)](LICENSE)

**⬇️ Install package:** [OJS 3.5](https://github.com/OJSBR/recommendBySimilarity/releases/download/2.1.0.3/recommendBySimilarity-2.1.0.3.tar.gz) · [OJS 3.3](https://github.com/OJSBR/recommendBySimilarity/releases/download/2.0.0.1-ojs3.3/recommendBySimilarity-2.0.0.1-ojs3.3.tar.gz) — or browse all [Releases](../../releases).

The **"Similar Articles"** section on the article page — the same feature journals already
know, rebuilt so that it is **read from a cache instead of searched for while a reader waits**.

> **Originally written by the [Public Knowledge Project](https://pkp.sfu.ca) — Simon Fraser
> University and John Willinsky — and distributed with OJS.** This is a rewrite of their
> plugin for OJS 3.5, keeping the feature, the ranking and the markup, and changing where the
> work happens; maintained by [OJSBR](https://ojsbr.com). Details in
> [Credits & authorship](#credits--authorship).

## Compatibility & branches

| OJS version | Branch | Plugin release |
|-------------|--------|----------------|
| OJS 3.5.x   | [`stable-3_5_0`](../../tree/stable-3_5_0) *(default)* | 2.1.0.3 |
| OJS 3.3.x   | [`stable-3_3_0`](../../tree/stable-3_3_0) | 2.0.0.1-ojs3.3 |

## The problem

The original plugin runs a **full search of the journal on every view of an article**: it takes
the article's keywords and asks the submission collector for the best matches, ordered by
search ranking.

That ordering is where the time goes. `Collector::ORDERBY_SEARCH_RANKING` sorts with **two
correlated subqueries** — "how many of these keywords does this submission match" and "how
many times" — evaluated **once per candidate row**. On a journal whose search index holds
3.4 million rows, one article costs:

| Sample | Time per view |
|--------|---------------|
| average of 25 articles | **8.0 s** |
| random sample, per article | **20 – 25 s** |
| worst case measured | **22.5 s** |

Rebuilding that for the whole journal the original way would be roughly **29 hours of CPU**.

> **This is not really a plugin problem.** The quadratic ordering lives in OJS core, so it
> costs the same on any search-ranked query. The fix belongs upstream too, and we have raised
> it with PKP.

## What it does

The same question, the same terms, the same ranking — asked once, in the background, as a
single grouped scan of the rows that actually contain the terms:

| | original | this plugin (cache miss) | this plugin (cache hit) |
|---|---|---|---|
| per article view | 8 – 25 s | **50.8 ms** | **0.11 ms** |
| whole journal (4,823 articles) | ~29 h of CPU | **196 s** | — |

Term extraction is done by **the core's own code** (`SubmissionSearchIndex::filterKeywords`,
same 20-term cap) and the ordering is **the core's own** — distinct terms matched first, then
total matches. On a sample, 5 to 9 of the first 10 results are identical to the original's;
the remainder is tie-breaking.

## Installation

1. Download the package from [Releases](../../releases) and install it through
   **Settings → Website → Plugins → Upload A New Plugin**, or drop the folder into
   `plugins/generic/recommendBySimilarity`.
   **Do not rename the folder** — OJS derives the plugin's namespace from the directory name.
2. Enable it in **Settings → Website → Plugins**. Enabling creates its two tables.
3. **The section will not appear straight away** — see *After enabling* below. To fill it in
   one pass instead of waiting:

```bash
php plugins/generic/recommendBySimilarity/tools/buildRecommendations.php --pause=150
```

Run it as the account that owns the files, never as root. `--help` lists the options.

The plugin relies on the search index OJS already maintains. If that index is stale, rebuild it
first (`php tools/rebuildSearchIndex.php`), or the lists will be built from whatever is there.

### After enabling: the section does not appear yet

**This is expected, and it is the plugin working as designed.** Enabling creates the tables but
leaves them empty; no search runs while a reader waits. Until an article has been searched for,
it simply shows no section.

How long the filling takes depends on how the site runs its scheduled tasks:

| | pace | a journal of 1,000 articles | of 5,000 |
|---|---|---|---|
| **With cron** (recommended) | 250 articles every 15 min | about **1 hour** | about **5 hours** |
| **Without cron** (`[schedule] task_runner`, the default) | up to 250 articles a minute, but only while people are visiting the site | minutes to hours, depending on traffic | idem |
| **By hand, once** | the whole journal in one pass | seconds to a minute | **196 s** on the journal this was measured on |

If you would rather not wait:

```bash
php plugins/generic/recommendBySimilarity/tools/buildRecommendations.php --pause=150
```

This plugin reads the search index OJS already maintains. **If that index is stale or empty, the
lists follow it** — rebuild it first with `php tools/rebuildSearchIndex.php` if in doubt.

You can watch it fill up in **Settings → Website → Plugins → Recommend Similar Articles →
Settings**, or with `tools/buildRecommendations.php --status`.

### Tables it creates

Two, both new — **no OJS table is modified**, and there is no index table: the search index OJS
already maintains is the right index for this question.

| table | what it holds |
|---|---|
| `recommend_similarity_cache` | the ordered list of similar submissions for each article |
| `recommend_similarity_state` | when each article was computed, and the search phrase it came from (used by the "refine this search" link) |

On a journal with 4,823 published articles they take about **42 MB** together, most of it the
cache — storing 50 similar articles each. Twenty is about 16 MB and still two pages deep. Every
row is tied to its submission with `ON DELETE CASCADE`, so uninstalling is a matter of dropping
the two tables.

## Configuration

**Settings → Website → Plugins → Recommend Similar Articles → Settings**, showing coverage and:

| Setting | Default | What it is for |
|---|---|---|
| Similar articles per page | 10 | What the reader sees at a time |
| Maximum stored per article | 50 | How deep paging can go; also the disk cost |
| Submissions refreshed per run | 250 | The size of each slice |
| Refresh lists older than | 30 days | How stale a list may get |
| Enrol at most | 0 (no limit) | Cap for trying the plugin out on part of a journal |
| Keep the rendered section for | 168 h | Lifetime of the rendered HTML |
| Search while the reader waits | off | See below |

**Leave "search while the reader waits" off on any journal of size** — with it off, an article
that has not been searched yet shows no section and costs one indexed query.

Storage is the one figure worth watching: 50 stored per article is about 39 MB on a journal of
4,823 articles. Twenty is about 16 MB and still two pages deep.

## How it works (technical)

- **Since 2.1.0.3 the pages of the list are gone through in place.** The article page has the first page
  of the list, with the pagination of the theme; its links stay on the article
  (`#articlesBySimilarityPage=N`, no new address) and the script asks the plugin for that page
  (`{journal}/recommendbysimilarity/page?submissionId=&page=`, only for a published article of the
  journal) and puts it in the place of the section (`js/recommendBySimilarity.js`). Robots walked `?articlesBySimilarityPage=N` one by one, each a whole article
  page that no page cache kept (3 to 9% of the PHP time of our servers); an old address with the
  parameter gets the article, and the OJSBR page cache serves it from the copy of the article.
  Each page of the list costs what one page cost before, and the copies of the section kept by 2.0.0.5
  stay good (the key of the cache did not change; the script takes their old links in place).
  **2.1.0.0 to 2.1.0.2 were never released:** it built every page of the list (up to 50 articles) in each article
  page and changed the key of the cache, and an update throws every kept copy away at once.

Two layers, and no index table — **the search index OJS already maintains is exactly the right
index for this question**; what was missing was somewhere to write the answer down.

1. **Rendered HTML** in the Laravel cache, keyed by submission, state version, settings stamp,
   locale, page and plugin version (so an update shows at once).
2. **`recommend_similarity_cache`** — the ordered list of similar submission ids.
   `recommend_similarity_state` records when each was computed and the search phrase it came
   from (which is what the "refine this search" link uses).

The scheduled task (every 15 minutes) refreshes **a slice**: never-computed first, then least
recently computed. Nothing expires at the same moment, so a refresh is never a stampede.
Publishing, unpublishing or deleting an article queues that article; its neighbours are picked
up by the rolling refresh, since naming everything that shares a term would be expensive and
one new article rarely reorders anybody's top ten.

**The "advanced similarity search" link** carries the first 5 terms joined by OR, with
`rel="nofollow"` — not the whole phrase. The core search ANDs every word, and crawlers that
turn `%20` into `%2B` glue the words into one exact phrase with two tables per word: the whole
phrase of an article in three languages made 40-odd tables that MariaDB spent hours planning
(seen on a production server in September 2026). Five terms stay cheap either way.

No OJS table is modified. Uninstalling is `DROP`.

## Tests

Three suites, all of them run against OJS 3.5.0.3 before this release
(details and the list of cases in tests/):

| Suite | What it covers | Result |
|---|---|---|
| [`tests/RecommendBySimilarityTest.php`](tests/RecommendBySimilarityTest.php) | terms, the co-occurrence query, the store, and publishing through to the reader — against a real database | **34 cases, 34 passed** |
| [`tests/SimilarityFinderTest.php`](tests/SimilarityFinderTest.php) | the term-extraction contract (PHPUnit, no database) | **passed** |
| [`cypress/tests/functional/`](cypress/tests/functional) | enabling, the settings screen and the article page, in a browser | **7 tests, 7 passed** |

```bash
php lib/pkp/lib/vendor/bin/phpunit --configuration lib/pkp/tests/phpunit.xml plugins/generic/recommendBySimilarity/tests
cd lib/pkp/tests && ../lib/vendor/bin/phpunit -c phpunit.xml --testsuite ApplicationPlugins
npx cypress run --spec 'cypress/tests/**/RecommendBySimilarity.cy.js'
```

The regression suite creates its own submissions and deletes them again; run it on a test
installation. The Cypress spec defaults to the PKP test data but runs against any journal
through `cypress.env.json` — where `captcha_on_login` is on, turn it off for the run — no captcha is ever solved by the spec —
and works whatever language the interface is in.

One case deserves singling out: **B09 runs the core's own `ORDERBY_SEARCH_RANKING` query — the
slow one — for one article and compares the result with this plugin's.** That is the guarantee
that replacing two correlated subqueries with a single grouped scan changed the cost and not the
answer.

## Credits & authorship

- **[Public Knowledge Project](https://pkp.sfu.ca), Simon Fraser University and John
  Willinsky** — authors of the original `recommendBySimilarity` plugin, of the feature, of the
  ranking this plugin reproduces and of the template markup it keeps. Copyright (c) 2014–2025
  Simon Fraser University, (c) 2003–2025 John Willinsky.
- **[OJSBR](https://ojsbr.com)** — the 3.5 rewrite: the grouped co-occurrence query, the
  materialised cache, the scheduled slice-refresh and the settings panel.

## Contributing

Issues and pull requests are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

GNU GPL v3 — see [LICENSE](LICENSE), the same licence as OJS and as the original plugin.

---

## 🇧🇷 Português

A seção **"Artigos Semelhantes"** na página do artigo — a mesma funcionalidade que as revistas
já conhecem, reconstruída para ser **lida de um cache em vez de pesquisada enquanto o leitor
espera**.

> **Escrito originalmente pelo [Public Knowledge Project](https://pkp.sfu.ca) — Simon Fraser
> University e John Willinsky — e distribuído com o OJS.** Esta é uma reescrita do plugin deles
> para o OJS 3.5, que mantém a funcionalidade, o critério de ordenação e a marcação, mudando
> onde o trabalho acontece; mantida pela [OJSBR](https://ojsbr.com). Detalhes em
> [Créditos e autoria](#créditos-e-autoria).

### Compatibilidade e branches

| Versão do OJS | Branch | Versão do plugin |
|---------------|--------|------------------|
| OJS 3.5.x     | [`stable-3_5_0`](../../tree/stable-3_5_0) *(padrão)* | 2.1.0.3 |
| OJS 3.3.x     | [`stable-3_3_0`](../../tree/stable-3_3_0) | 2.0.0.1-ojs3.3 |

### O que faz

O plugin original executa **uma busca completa na revista a cada visualização de artigo**. O
custo está na ordenação: o `ORDERBY_SEARCH_RANKING` do OJS ordena com **duas subconsultas
correlacionadas**, avaliadas **por linha candidata**. Numa revista cujo índice de busca tem 3,4
milhões de linhas, isso dá de **20 a 25 segundos por artigo** (média de 25 artigos: 8,0 s).

> **Isso não é bem um problema do plugin.** A ordenação quadrática está no núcleo do OJS, então
> custa o mesmo em qualquer consulta ordenada por relevância — inclusive na busca do site. A
> correção também pertence ao núcleo, e já levamos o caso à PKP.

| | original | este plugin (sem cache de HTML) | este plugin (com cache) |
|---|---|---|---|
| por visualização | 8 a 25 s | **50,8 ms** | **0,11 ms** |
| revista inteira (4.823 artigos) | ~29 h de CPU | **196 s** | — |

Os termos são extraídos **pelo próprio código do núcleo** (`filterKeywords`, com o mesmo teto
de 20 termos) e a ordenação é **a do próprio núcleo** — termos distintos primeiro, depois total
de ocorrências. Numa amostra, de 5 a 9 dos 10 primeiros resultados são idênticos aos do
original; o restante é desempate.

### Instalação

1. Baixe o pacote em [Releases](../../releases) e instale por **Configurações → Website →
   Plugins → Enviar novo plugin**, ou copie a pasta para
   `plugins/generic/recommendBySimilarity`. **Não renomeie a pasta.**
2. Habilite em **Configurações → Website → Plugins**. Ao habilitar, as duas tabelas são criadas.
3. **A seção não aparece de imediato** — veja *Depois de habilitar*, abaixo. Para preencher de
   uma vez, em vez de esperar:

```bash
php plugins/generic/recommendBySimilarity/tools/buildRecommendations.php --pause=150
```

Rode como o dono dos arquivos, nunca como root. O plugin usa o índice de busca que o OJS já
mantém; se ele estiver desatualizado, reconstrua antes (`php tools/rebuildSearchIndex.php`).

### Depois de habilitar: a seção ainda não aparece

**Isso é esperado, e é o plugin funcionando como projetado.** Habilitar cria as tabelas, mas elas
nascem vazias; nenhuma busca roda com o leitor esperando. Enquanto um artigo não tiver sido
pesquisado, ele simplesmente não exibe a seção.

Quanto tempo leva para preencher depende de como o site executa as tarefas agendadas:

| | ritmo | revista de 1.000 artigos | de 5.000 |
|---|---|---|---|
| **Com cron** (recomendado) | 250 artigos a cada 15 min | cerca de **1 hora** | cerca de **5 horas** |
| **Sem cron** (`[schedule] task_runner`, o padrão) | até 250 artigos por minuto, mas só enquanto houver visitas ao site | de minutos a horas, conforme o tráfego | idem |
| **Na mão, uma vez** | a revista inteira de uma vez | de segundos a um minuto | **196 s** na revista onde isto foi medido |

Se preferir não esperar:

```bash
php plugins/generic/recommendBySimilarity/tools/buildRecommendations.php --pause=150
```

Este plugin lê o índice de busca que o próprio OJS mantém. **Se esse índice estiver
desatualizado ou vazio, as listas seguem o que houver nele** — na dúvida, reconstrua antes com
`php tools/rebuildSearchIndex.php`.

Dá para acompanhar o preenchimento em **Configurações → Website → Plugins → Recomendar artigos
semelhantes → Configurações**, ou com `tools/buildRecommendations.php --status`.

### Tabelas que ele cria

Duas, ambas novas — **nenhuma tabela do OJS é alterada**, e não há tabela de índice: o índice de
busca que o OJS já mantém é o índice certo para esta pergunta.

| tabela | o que guarda |
|---|---|
| `recommend_similarity_cache` | a lista ordenada de artigos semelhantes para cada artigo |
| `recommend_similarity_state` | quando cada artigo foi calculado e a frase de busca que originou a lista (usada no link de pesquisa avançada) |

Numa revista com 4.823 artigos publicados, as duas somam cerca de **42 MB**, quase tudo na
tabela de cache — que guarda 50 semelhantes por artigo. Com 20 ficam uns 16 MB, ainda rendendo
duas páginas. Cada linha está presa à sua submissão com `ON DELETE CASCADE`, então desinstalar é
apagar as duas tabelas.

### Configuração

Em **Configurações → Website → Plugins → Recomendar artigos semelhantes → Configurações**:
semelhantes por página, máximo armazenado por artigo, tamanho do lote por execução, idade
máxima antes de recalcular, teto de submissões inscritas e duração do cache de HTML.

**Deixe "buscar enquanto o leitor espera" desligado** em revista de porte. Vale olhar o
armazenamento: 50 por artigo dão ~39 MB numa revista de 4.823 artigos; 20 dão ~16 MB e ainda
rendem duas páginas.

### Como funciona (técnico)

- **Desde a 2.1.0.3 as páginas da lista são trocadas na própria página.** A página do artigo traz a
  primeira página da lista, com a paginação do tema; os links dela ficam no artigo
  (`#articlesBySimilarityPage=N`, nenhum endereço novo) e o script pede essa página ao plugin
  (`{revista}/recommendbysimilarity/page?submissionId=&page=`, só para artigo publicado da revista) e a põe
  no lugar da seção (`js/recommendBySimilarity.js`). Robôs
  folheavam `?articlesBySimilarityPage=N`, cada um uma página de artigo inteira que nenhum cache guardava
  (3 a 9% do PHP dos nossos servidores); endereço antigo com o parâmetro mostra o artigo, e o cache de
  páginas da OJSBR serve da cópia do artigo. Cada página da lista custa o mesmo que antes, e as cópias da
  seção guardadas pela 2.0.0.5 continuam valendo (a chave do cache não mudou; o script trata os links
  antigos delas no lugar). **As 2.1.0.0 a 2.1.0.2 nunca foram publicadas:** montava todas as páginas da lista (até 50
  artigos) em cada página de artigo e mudava a chave do cache, e a atualização jogava fora todas as cópias
  guardadas de uma vez.

Duas camadas e **nenhuma tabela de índice** — o índice de busca que o OJS já mantém é
exatamente o índice certo para esta pergunta; o que faltava era onde escrever a resposta. O
HTML renderizado fica no cache do Laravel; a tabela `recommend_similarity_cache` guarda a lista
pronta, e `recommend_similarity_state` registra quando foi calculada e a frase de busca que a
originou. A chave do HTML inclui a versão do plugin, para uma atualização aparecer na hora.

**O link de "pesquisa avançada por similaridade"** leva os 5 primeiros termos unidos por OR,
com `rel="nofollow"`, e não a frase inteira. A busca do núcleo exige todas as palavras, e
robôs que trocam `%20` por `%2B` colam as palavras numa frase exata com duas tabelas por
palavra: a frase inteira de um artigo em três idiomas gerava 40 e tantas tabelas, que o MariaDB
passava horas planejando (visto num servidor de produção em setembro de 2026). Com 5 termos a
busca fica barata nos dois casos.

A tarefa agendada roda a cada 15 minutos e atualiza **uma fatia**, começando pelos nunca
calculados. Nada expira ao mesmo tempo. Publicar, despublicar ou excluir um artigo recoloca
esse artigo na fila; os vizinhos são cobertos pela renovação rolante.

Nenhuma tabela do OJS é alterada. Desinstalar é `DROP`.

### Testes

Três suítes, todas executadas contra o OJS 3.5.0.3 antes desta versão (a lista de casos está em
tests/): a de regressão (`tests/RecommendBySimilarityTest.php`), que cobre os termos,
a consulta de co-ocorrência, o armazenamento e o caminho da publicação até o leitor contra um
banco real — **34 casos, 34 passaram**; a unitária em PHPUnit
(`tests/SimilarityFinderTest.php`) — **passou**; e a funcional em Cypress, que cobre habilitar o
plugin, a tela de configurações e a página do artigo no navegador — **7 testes, 7 passaram**.

Um caso merece destaque: **o B09 executa a consulta original do núcleo (a lenta,
`ORDERBY_SEARCH_RANKING`) para um artigo e compara com o resultado deste plugin.** É a garantia
de que trocar duas subconsultas correlacionadas por uma varredura agrupada mudou o custo, e não
a resposta.

A suíte de regressão cria e apaga as próprias submissões: rode em instalação de teste. O Cypress
usa por padrão a base de testes da PKP, mas roda contra qualquer revista via `cypress.env.json`.

### Créditos e autoria

- **[Public Knowledge Project](https://pkp.sfu.ca), Simon Fraser University e John Willinsky**
  — autores do plugin `recommendBySimilarity` original, da funcionalidade, do critério de
  ordenação que este plugin reproduz e da marcação do template que ele preserva. Copyright (c)
  2014–2025 Simon Fraser University, (c) 2003–2025 John Willinsky.
- **[OJSBR](https://ojsbr.com)** — a reescrita para o 3.5: a consulta agrupada de
  co-ocorrência, o cache materializado, a atualização em fatias e o painel de configurações.

### Licença

GNU GPL v3 — veja [LICENSE](LICENSE), a mesma licença do OJS e do plugin original.
