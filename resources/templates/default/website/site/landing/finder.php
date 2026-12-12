<a class="st-skip" href="#main">{{t:site.skip}}</a>

<div class="st-root" x-data="page">
  {{header}}

  <main id="main">
    <section class="st-page-hero st-page-hero--finder" aria-labelledby="st-page-title">
      <div class="st-hero__bg" aria-hidden="true">
        <span class="st-blob st-blob--1"></span><span class="st-blob st-blob--2"></span><span class="st-blob st-blob--3"></span>
      </div>
      <div class="st-container st-page-hero__inner st-page-hero__inner--center">
        <span class="st-finder__icon st-rise" style="--d:0" aria-hidden="true"><i class="bi bi-ticket-detailed"></i></span>
        <p class="st-eyebrow st-rise" style="--d:1">{{t:site.finder.eyebrow}}</p>
        <h1 class="st-page-hero__title st-rise" style="--d:1" id="st-page-title">{{t:site.finder.title}}</h1>
        <p class="st-page-hero__subtitle st-rise" style="--d:2">{{t:site.finder.subtitle}}</p>

        <form class="st-ask st-finder__form st-rise" style="--d:3" method="get" action="{{URL}}/sortitionListAll" novalidate
              x-data="{ empty: false }" @submit="if (!$refs.code.value.trim()) { $event.preventDefault(); empty = true; $refs.code.focus(); }">
          <label class="st-ask__label" for="st-finder-code">{{t:site.finder.label}}</label>
          <div class="st-ask__box {{box_class}}" :class="empty && 'is-invalid'">
            <i class="bi bi-link-45deg" aria-hidden="true"></i>
            <input id="st-finder-code" name="code" type="text" inputmode="url" autocomplete="off" maxlength="300" x-ref="code" @input="empty = false"
                   value="{{code}}" placeholder="{{t:site.finder.placeholder}}" aria-describedby="st-finder-hint{{error_ref}}" {{invalid_attr}} {{autofocus}}>
            <button type="submit" class="st-btn st-btn--primary">
              <span>{{t:site.finder.submit}}</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
            </button>
          </div>
          <p class="st-finder__hint" id="st-finder-hint">{{t:site.finder.hint}}</p>
          <p class="st-finder__error" role="alert" x-show="empty" x-cloak><i class="bi bi-exclamation-circle" aria-hidden="true"></i>{{t:site.finder.empty}}</p>
          {{error}}
        </form>
      </div>
    </section>

    <section class="st-section st-section--tight" aria-labelledby="st-steps-title">
      <div class="st-container">
        <h2 class="st-section__title st-center" id="st-steps-title" data-reveal>{{t:site.finder.steps_title}}</h2>
        <ol class="st-join">
          <li class="st-join__step" data-reveal style="--d:0"><span class="st-join__num" aria-hidden="true">1</span><i class="bi bi-link-45deg" aria-hidden="true"></i><h3>{{t:site.finder.step_1_title}}</h3><p>{{t:site.finder.step_1_text}}</p></li>
          <li class="st-join__step" data-reveal style="--d:1"><span class="st-join__num" aria-hidden="true">2</span><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i><h3>{{t:site.finder.step_2_title}}</h3><p>{{t:site.finder.step_2_text}}</p></li>
          <li class="st-join__step" data-reveal style="--d:2"><span class="st-join__num" aria-hidden="true">3</span><i class="bi bi-qr-code" aria-hidden="true"></i><h3>{{t:site.finder.step_3_title}}</h3><p>{{t:site.finder.step_3_text}}</p></li>
        </ol>
      </div>
    </section>

    <section class="st-section st-section--tint st-section--tight">
      <div class="st-container st-finder__grid">
        <div class="st-tip st-finder__card" data-reveal>
          <i class="bi bi-shield-lock" aria-hidden="true"></i>
          <h2>{{t:site.finder.why_title}}</h2>
          <p>{{t:site.finder.why_text}}</p>
        </div>
        <div class="st-tip st-finder__card" data-reveal style="--d:1">
          <i class="bi bi-patch-check" aria-hidden="true"></i>
          <h2>{{t:site.finder.safety_title}}</h2>
          <ul class="st-checklist">
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.finder.safety_1}}</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.finder.safety_2}}</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>{{t:site.finder.safety_3}}</li>
          </ul>
          <a class="st-link" href="{{URL}}/terms-of-service">{{t:site.finder.safety_link}} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
      </div>
    </section>

    <section class="st-final" aria-labelledby="st-final-title">
      <div class="st-container st-final__inner" data-reveal>
        <h2 id="st-final-title">{{t:site.finder.create_title}}</h2>
        <p>{{t:site.finder.create_text}}</p>
        <a class="st-btn st-btn--light st-btn--lg" href="{{URL}}/#builder">{{t:site.finder.create_cta}}<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
      </div>
    </section>
  </main>

  {{footer}}
</div>

<script type="application/json" id="st-data">{{data}}</script>
