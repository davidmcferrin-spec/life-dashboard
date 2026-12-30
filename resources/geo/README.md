# Map data

- `airports.csv`: IATA code, ICAO code, name, city, country, latitude, longitude, time zone. Made from the airportsdata package 20261229 (MIT, copyright Mike Borsetti, includes data from mwgg/Airports, copyright mwgg). Only airports with an IATA code are kept.
- `cities.csv`: name, state or province (US and Canada), country, latitude, longitude, population, the biggest first. From [GeoNames](https://www.geonames.org) (CC BY 4.0), through the all-the-cities package 3.1.0 (MIT, copyright 2018 Nabil Ashraf). US cities of 1,000 people or more and others of 15,000 or more. It names a place on the Rules page, so no map service is asked.
- `public/assets/geo/world.json`: land and borders from Natural Earth (public domain, through world-atlas 2.0.2) and state lines from the US Census (public domain, through us-atlas 3.0.1), simplified to SVG paths. Units are tenths of a degree in Web Mercator. Antarctica is left out.

The travel map draws from the airports and `world.json`, so no map service is told where anyone has been.

## all-the-cities license

MIT, copyright (c) 2018 Nabil Ashraf. The terms are the same text as below.

## airportsdata license

The MIT License (MIT)

Copyright (c) 2020- Mike Borsetti <mike@borsetti.com>

This project includes data from https://github.com/mwgg/Airports Copyright
(c) 2014 mwgg

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
