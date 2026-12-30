#!/usr/bin/env python3
"""Draw the WordPress.org icon and banners into .wordpress-org/ from the logo in
assets/img, so a new logo there means running this once. Needs rsvg-convert."""
import pathlib, re, subprocess

root = pathlib.Path(__file__).resolve().parent.parent
img, out = root / "assets/img", root / ".wordpress-org"
out.mkdir(exist_ok=True)


def png(svg, name, width):
    subprocess.run(["rsvg-convert", "-w", str(width), "-o", str(out / name)], input=svg.encode(), check=True)


icon = (img / "icon.svg").read_text().replace(' rx="14.5"', "")
png(icon, "icon-128x128.png", 128)
png(icon, "icon-256x256.png", 256)

logo = (img / "logo-reversed.svg").read_text()
left, top, width, height = map(float, re.search(r'viewBox="([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+)"', logo).groups())
inner = re.search(r"<svg[^>]*>(.*)</svg>", logo, re.S).group(1)
scale = 420 / width
banner = (
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 772 250"><rect width="772" height="250" fill="#17132E"/>'
    f'<g transform="translate({(772 - 420) / 2} {(250 - height * scale) / 2}) scale({scale}) translate({-left} {-top})">{inner}</g></svg>'
)
png(banner, "banner-772x250.png", 772)
png(banner, "banner-1544x500.png", 1544)
