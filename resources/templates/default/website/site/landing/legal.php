<a class="st-skip" href="#main">{{t:site.skip}}</a>

<div class="st-root" x-data="page">
  {{header}}

  <main id="main">
    <section class="st-page-hero" aria-labelledby="st-page-title">
      <div class="st-hero__bg" aria-hidden="true">
        <span class="st-blob st-blob--1"></span><span class="st-blob st-blob--2"></span>
      </div>
      <div class="st-container st-page-hero__inner">
        <nav class="st-crumbs st-rise" style="--d:0" aria-label="{{t:site.crumbs}}">
          <a href="{{URL}}/">{{t:site.brand}}</a><i class="bi bi-chevron-right" aria-hidden="true"></i><span aria-current="page">{{page_title}}</span>
        </nav>
        <p class="st-eyebrow st-rise" style="--d:1">{{eyebrow}}</p>
        <h1 class="st-page-hero__title st-rise" style="--d:1" id="st-page-title">{{page_title}}</h1>
        <p class="st-page-hero__subtitle st-rise" style="--d:2">{{intro}}</p>
      </div>
    </section>

    <section class="st-container st-gist" aria-labelledby="st-gist-title" data-reveal>
      <h2 class="st-gist__title" id="st-gist-title"><i class="bi bi-lightbulb" aria-hidden="true"></i>{{t:legal.summary_title}}</h2>
      <ul class="st-gist__list">{{summary}}</ul>
      <p class="st-gist__note">{{t:legal.summary_note}}</p>
    </section>

    <div class="st-container st-legal">
      <aside class="st-toc">
        <details class="st-toc__box" open x-ref="toc">
          <summary>{{t:legal.on_this_page}}<i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
          <ol>{{toc}}</ol>
        </details>
      </aside>

      <article class="st-legal__body">
        {{sections}}

        <div class="st-legal__contact" data-reveal>
          <i class="bi bi-chat-dots" aria-hidden="true"></i>
          <div>
            <h2>{{t:legal.contact_title}}</h2>
            <p>{{t:legal.contact_text}}</p>
          </div>
          <a class="st-btn st-btn--cta" href="{{support_url}}" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i>{{t:legal.contact_cta}}</a>
        </div>

        <p class="st-legal__also">{{t:legal.see_also}}: <a href="{{other_url}}">{{other_label}}</a> · <a href="#main">{{t:legal.back_top}} <i class="bi bi-arrow-up" aria-hidden="true"></i></a></p>
      </article>
    </div>
  </main>

  {{footer}}
</div>

<script type="application/json" id="st-data">{{data}}</script>
