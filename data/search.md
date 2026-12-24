# 搜索

## 搜索引擎配置

1. 先去掉每行前后的空格，第一个有效字符为“-”或“*”的行才是有效数据。
2. 一行中用“|”分隔：第一段是名称，第二段是网址；网址只要包含“/”即为有效，支持相对网址。
3. 只有一个字段或第二个字段不是网址时，该行代表搜索引擎分类，否则代表一个搜索引擎。
4. 数据定义格式为： `名称|网址|提示|输入栏样式|按钮样式`，后三项可选。
5. 网址中`%1`代表输入的待搜索内容，如果不含`%1`，搜索内容将附加到网址最后。
6. 样式定义为 css，它具有最高优先级，如果不存在使用默认样式。

- 综合搜索
  - 百度|https://www.baidu.com/s?wd=
  - Bing|https://cn.bing.com/search?q=
  - Google|https://www.google.com/search?q=
  - 360搜索|https://www.so.com/s?q=
  - 搜狗|https://www.sogou.com/web?query=
  - 夸克搜索|https://quark.sm.cn/s?q=
  - DuckDuckGo|https://duckduckgo.com/?q=
  - Brave Search|https://search.brave.com/search?q=
  - Ecosia|https://www.ecosia.org/search?q=
  - Startpage|https://www.startpage.com/sp/search?query=
  - Yahoo|https://search.yahoo.com/search?p=
  - Yandex|https://yandex.com/search/?text=
  - 秘塔AI搜索|https://metaso.cn/?q=
  - Perplexity|https://www.perplexity.ai/search?q=
- 学术百科
  - 百度百科|https://baike.baidu.com/search?word=
  - 维基百科|https://zh.wikipedia.org/w/index.php?search=
  - 百度学术|https://xueshu.baidu.com/s?wd=
  - 中国知网|https://kns.cnki.net/kns8s/defaultresult/index?kw=
  - 万方数据|https://s.wanfangdata.com.cn/paper?q=
  - Google Scholar|https://scholar.google.com/scholar?q=
  - arXiv|https://arxiv.org/search/?query=
  - PubMed|https://pubmed.ncbi.nlm.nih.gov/?term=
  - Semantic Scholar|https://www.semanticscholar.org/search?q=
  - WolframAlpha|https://www.wolframalpha.com/input?i=
- 社交资讯
  - 知乎|https://www.zhihu.com/search?q=
  - 微博|https://s.weibo.com/weibo?q=
  - 小红书|https://www.xiaohongshu.com/search_result?keyword=
  - 今日头条|https://so.toutiao.com/search?keyword=
  - 微信搜一搜|https://weixin.sogou.com/weixin?type=2&query=
  - Reddit|https://www.reddit.com/search/?q=
  - Hacker News|https://hn.algolia.com/?q=
  - X|https://x.com/search?q=
- 影音图书
  - 哔哩哔哩|https://search.bilibili.com/all?keyword=
  - 豆瓣电影|https://search.douban.com/movie/subject_search?search_text=
  - 豆瓣读书|https://search.douban.com/book/subject_search?search_text=
  - YouTube|https://www.youtube.com/results?search_query=
  - QQ音乐|https://y.qq.com/n/ryqq/search?w=
  - IMDb|https://www.imdb.com/find?q=
  - Spotify|https://open.spotify.com/search/
  - 喜马拉雅|https://www.ximalaya.com/search/
- 购物比价
  - 淘宝|https://s.taobao.com/search?q=
  - 天猫|https://list.tmall.com/search_product.htm?q=
  - 京东|https://search.jd.com/Search?keyword=
  - 什么值得买|https://search.smzdm.com/?s=
  - 慢慢买|https://s.manmanbuy.com/default.aspx?key=
  - 苏宁易购|https://search.suning.com/
  - 1688|https://s.1688.com/selloffer/offer_search.htm?keywords=
  - Amazon|https://www.amazon.com/s?k=
  - eBay|https://www.ebay.com/sch/i.html?_nkw=
- 软件应用
  - 腾讯软件中心|https://pc.qq.com/search.html#!keyword=
  - 360软件宝库|https://baoku.360.cn/soft/search?kw=
  - 华军软件园|https://www.onlinedown.net/search?searchname=
  - 小众软件|https://www.appinn.com/?s=
  - 果核剥壳|https://www.ghxi.com/?s=
  - AlternativeTo|https://alternativeto.net/browse/search/?q=
  - SourceForge|https://sourceforge.net/directory?q=
  - Google Play|https://play.google.com/store/search?q=
  - F-Droid|https://f-droid.org/en/search/?q=
- 开发技术
  - GitHub|https://github.com/search?q=
  - Gitee|https://search.gitee.com/?q=
  - GitLab|https://gitlab.com/search?search=
  - Stack Overflow|https://stackoverflow.com/search?q=
  - MDN|https://developer.mozilla.org/zh-CN/search?q=
  - 菜鸟教程|https://www.runoob.com/?s=
  - 掘金|https://juejin.cn/search?query=
  - CSDN|https://so.csdn.net/so/search?q=
  - npm|https://www.npmjs.com/search?q=
  - PyPI|https://pypi.org/search/?q=
  - Docker Hub|https://hub.docker.com/search?q=
- 生活工具
  - 百度翻译|https://fanyi.baidu.com/mtpe-individual/multimodal?query=
  - 有道翻译|https://www.youdao.com/result?word=
  - Google 翻译|https://translate.google.com/?sl=auto&tl=zh-CN&text=
  - IP查询|https://www.ip138.com/iplookup.php?ip=
  - ZOL 产品报价|https://search.zol.com.cn/s/all.php?keyword=
  - Emoji 表情|https://www.emojiall.com/zh-hans/search_results?keywords=
  - iconfont|https://www.iconfont.cn/search/index?searchType=icon&q=
