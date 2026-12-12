<style>
  .site-global-notice { display: flex; align-items: flex-start; justify-content: center; gap: 10px; margin: 0; padding: 10px 16px; font: 500 0.9rem/1.45 system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; text-align: left; }
  .site-global-notice .bi { margin-top: 2px; flex-shrink: 0; }
  .site-global-notice--info { background: #eef2ff; color: #3730a3; }
  .site-global-notice--warning { background: #fffaeb; color: #93370d; }
  .site-global-notice--danger { background: #fef3f2; color: #b42318; }
</style>
<div class="site-global-notice site-global-notice--{{type}}" role="{{role}}">
  <i class="bi {{icon}}" aria-hidden="true"></i>
  <span>{{message}}</span>
</div>
