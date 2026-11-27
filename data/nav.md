# 导航

## 使用方法

1. 先去掉每行前后的空格，第一个有效字符为“-”或“*”的行才是有效数据。
2. 一行中用“|”分隔：第一段是名称，第二段是网址；网址只要包含“/”即为有效，支持相对网址（如 ./about.html、/docs/）。
3. 只有一个字段或第二个字段不是网址时，该行代表导航分类，否则代表一个链接。
4. 数据定义格式为： `名称|网址|提示|样式`，提示与样式可选，样式为 css 且优先级最高。
5. 单独写一行“-”（符号后无任何数据），其后的第一个网址会强制换行独占一行；写成 `- |网址`（名称为空）同样表示该网址强制换行。

- 新闻||网站|color:blue
    - 环球网| https://www.huanqiu.com/
    - 观察者网| https://www.guancha.cn/
    - 联合早报| http://www.zaobao.com/
    - 央视新闻| https://news.cctv.com/china/
    - 界面新闻|https://www.jiemian.com/
    - 钛媒体|https://www.tmtpost.com/
    - 澎湃新闻| https://www.thepaper.cn/
    - IT之家| https://www.ithome.com/
    - 滚动新闻| https://www.chinanews.com/scroll-news/news1.html
    - 环球视野| https://tophub.today/n/yjvQy54vbg
    - 搜狐| https://www.sohu.com/
    - 腾讯|https://www.qq.com/
    - 网易|https://www.163.com/
    - 今日头条|https://www.toutiao.com/
- 体育
    - 虎扑体育| https://www.hupu.com/
    - 直播8| https://www.zhibo8.cc/
    - 英超联赛| https://sports.qq.com/premierleague/
    - 新浪体育| https://sports.sina.com.cn/
    - 搜狐体育| https://sports.sohu.com/
    - 腾讯体育| https://sports.qq.com/
    - CCTV| http://sports.cntv.cn/
    - 凤凰体育| https://sports.ifeng.com/
    - NBA新闻| https://sports.qq.com/nba/index.shtml
    - ESPN| https://www.espn.com/

