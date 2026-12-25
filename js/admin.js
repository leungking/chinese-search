(function () {
  // Plain-JS admin settings (no build step): core registry API.
  var app = flarum.reg.get('core', 'admin/app');

  app.initializers.add('leungking-chinese-search-admin', function () {
    app.registry
      .for('leungking-chinese-search')
      .registerSetting({
        setting: 'leungking-chinese-search.traditional_enabled',
        type: 'bool',
        label: '繁体搜索（繁转简）',
        help: '搜繁体词时自动转简体匹配简体帖子（本机 OpenCC，不出服务器），原词也同时匹配。',
      })
      .registerSetting({
        setting: 'leungking-chinese-search.english_enabled',
        type: 'bool',
        label: '英文搜索（译成中文）',
        help: '搜英文词时自动译成中文匹配中文帖子，原词也同时匹配。翻译引擎与开关、优先级跟随「全站翻译」后台设置，译词有缓存。',
      })
      .registerSetting({
        setting: 'leungking-chinese-search.max_terms',
        type: 'number',
        label: '最多搜索词数',
        help: '空格分隔的词最多取几个（1–16，默认 8），词与词之间是「同时包含」。',
        min: 1,
        max: 16,
      });
  });
})();

module.exports = {};
