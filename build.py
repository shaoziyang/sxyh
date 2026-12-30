#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
构建脚本：把 data/ 下的五个 markdown 文件 + 必应每日壁纸写入 index.html 的内嵌数据区。

用法：
    python3 build.py

之后：
  - HTTP 模式：把 index.html、api.php、data/ 放到站点目录，
    用 php -S 127.0.0.1:8000 或 Apache/Nginx+PHP-FPM 提供访问，访问 http://localhost:8000/
    页面直接 fetch data/*.md，改文件自动刷新；点模块左上角 emoji 可在线编辑并保存。
    保存需在编辑框标题旁输入密码（默认 sxyh，见 api.php 顶部 $SAVE_PASSWORD），
    密码正确才写入；只有带密码校验的端点才会被接受，否则降级为下载 md。
    网址点击次数写入 data/<SERVER_ID>_sxyh_visits.sqlite（未设置 $SERVER_ID 时为 sxyh_visits.sqlite，需 PHP 开启 sqlite3 扩展），
    页面顶部按次数降序显示“最常访问”，定期后台刷新。
  - file 模式：直接双击 index.html；修改 md 后需重新运行本脚本以更新内嵌数据。
    本脚本会读取统计库的合计排行写入内嵌数据，使 file 模式也能显示“最常访问”。
"""

import datetime
import glob
import json
import os
import re
import socket
import sqlite3
import sys
import urllib.request

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
DATA_DIR = os.path.join(BASE_DIR, "data")
HTML_PATH = os.path.join(BASE_DIR, "index.html")
FILES = ["holidays", "proverb", "nav", "search", "todolist"]

# 图片说明页固定入口：该页总是展示最新必应壁纸，避免每天 build 更新过期链接
WALLPAPER_LINK = "https://peapix.com/bing/"

# 兜底壁纸（必应每日壁纸不可用时使用）
FALLBACK_WALLPAPER = {
    "url": "https://images.unsplash.com/photo-1507525428034-b723cf961d3e?w=1920&q=80",
    "copyright": "备用风景图",
    "link": WALLPAPER_LINK,
}


def read_md(name):
    path = os.path.join(DATA_DIR, name + ".md")
    if not os.path.exists(path):
        print(f"[警告] 缺少 {path}，使用空内容")
        return ""
    with open(path, "r", encoding="utf-8") as f:
        return f.read()


def normalize_server_id(sid):
    """与 api.php 一致：剥离端口与 IPv6 方括号，本机回环统一为 localhost。"""
    sid = sid.strip().lower()
    if sid.startswith("["):
        end = sid.find("]")
        if end > 0:
            sid = sid[1:end]
    else:
        sid = sid.split(":", 1)[0]
    if (sid in ("localhost", "localhost.localdomain", "::1", "0:0:0:0:0:0:0:1", "0.0.0.0", "::")
            or re.match(r"^127(\.\d{1,3}){3}$", sid)):
        return "localhost"
    return sid


def read_top_visits(limit=50):
    """从 data/sxyh_visits.sqlite 或 data/<SERVER_ID>_sxyh_visits.sqlite 的合计表读取排行，供 file 模式内嵌显示。"""
    pat = re.compile(r"^(?:([a-z0-9][a-z0-9.-]{0,119})_)?sxyh_visits\.sqlite$", re.I)
    suffix = "sxyh_visits.sqlite"
    cands = sorted(
        (p for p in glob.glob(os.path.join(DATA_DIR, "*sxyh_visits.sqlite"))
         if pat.match(os.path.basename(p)) and os.path.isfile(p)),
        key=lambda p: os.path.basename(p).lower(),
    )
    pref = normalize_server_id(socket.gethostname())
    pref = re.sub(r"[^a-z0-9.-]", "-", pref).strip(".-") or "localhost"
    def file_sid(p):
        prefix = os.path.basename(p)[:-len(suffix)].rstrip("_")
        return normalize_server_id(prefix) if prefix else "localhost"
    db_path = next((p for p in cands if file_sid(p) == pref), None)
    if not db_path and cands:
        db_path = cands[0]
    if not db_path:
        return []
    try:
        con = sqlite3.connect("file:" + db_path + "?mode=ro", uri=True)
        rows = con.execute(
            "SELECT url,name,count FROM visits_total WHERE count>0 "
            "ORDER BY count DESC, last DESC LIMIT ?", (limit,)
        ).fetchall()
        con.close()
        return [{"url": r[0], "name": r[1], "count": int(r[2])} for r in rows]
    except Exception as exc:
        print(f"[提示] 无法读取访问统计：{exc}")
        return []


def fetch_peapix_page_url():
    """从 peapix 的 JSON feed 中找当天的图片说明页（类似 https://peapix.com/bing/58457）。"""
    try:
        req = urllib.request.Request(
            "https://peapix.com/bing/feed", headers={"User-Agent": "Mozilla/5.0"}
        )
        with urllib.request.urlopen(req, timeout=10) as resp:
            items = json.loads(resp.read().decode("utf-8"))
        today = datetime.date.today().isoformat()
        for item in items:
            if item.get("date") == today and item.get("pageUrl"):
                return item["pageUrl"]
        # 找不到当天条目时退回第一条（最新）
        if items and items[0].get("pageUrl"):
            return items[0]["pageUrl"]
    except Exception as exc:
        print(f"[提示] 无法获取 peapix 图片说明页：{exc}")
    return "https://peapix.com/bing"


def fetch_bing_wallpaper():
    """调用必应每日壁纸接口，返回 {url, copyright, link}。失败返回兜底图。"""
    api = "https://www.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN"
    try:
        req = urllib.request.Request(api, headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=10) as resp:
            data = json.loads(resp.read().decode("utf-8"))
        img = data["images"][0]
        url = "https://www.bing.com" + img["url"]
        copyright = img.get("copyright", "")
        return {"url": url, "copyright": copyright, "link": WALLPAPER_LINK}
    except Exception as exc:
        print(f"[提示] 无法获取必应壁纸：{exc}，使用备用壁纸")
        return dict(FALLBACK_WALLPAPER)


def main():
    if not os.path.exists(HTML_PATH):
        print(f"[错误] 找不到 {HTML_PATH}")
        sys.exit(1)

    payload = {name: read_md(name) for name in FILES}
    payload["wallpaper"] = fetch_bing_wallpaper()
    payload["topVisited"] = read_top_visits()

    # 转义 < 防止 </script> 提前闭合；ensure_ascii=False 保留中文
    text = json.dumps(payload, ensure_ascii=False).replace("<", "\\u003c")

    with open(HTML_PATH, "r", encoding="utf-8") as f:
        html = f.read()

    pattern = re.compile(
        r'(<script id="embedded-data" type="application/json">)(.*?)(</script>)',
        re.DOTALL,
    )
    if not pattern.search(html):
        print("[错误] index.html 中找不到 embedded-data 数据区，构建失败")
        sys.exit(1)

    new_html = pattern.sub(lambda m: m.group(1) + text + m.group(3), html, count=1)

    with open(HTML_PATH, "w", encoding="utf-8") as f:
        f.write(new_html)

    print("[完成] 已更新 index.html 内嵌数据：")
    for name in FILES:
        print(f"  - {name}.md  ({len(payload[name])} 字节)")
    print(f"  - 壁纸：{payload['wallpaper']['url']}")
    print(f"  - 图片说明：{payload['wallpaper']['copyright']}")
    print(f"  - 图片链接：{payload['wallpaper'].get('link','')}")
    print(f"  - 最常访问：{len(payload['topVisited'])} 条（来自多服务器合计表）")


if __name__ == "__main__":
    main()
