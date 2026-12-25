<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:sm="http://www.sitemaps.org/schemas/sitemap/0.9"
    xmlns:xhtml="http://www.w3.org/1999/xhtml"
    exclude-result-prefixes="sm xhtml">
  <xsl:output method="html" encoding="UTF-8" indent="yes"/>
  <xsl:template match="/">
    <html lang="cs">
      <head>
        <meta charset="UTF-8"/>
        <meta name="robots" content="noindex"/>
        <title>Sitemap</title>
        <link rel="stylesheet" href="assets/css/sitemap.css?v=1"/>
      </head>
      <body>
        <h1>XML Sitemap</h1>
        <p>URL: <xsl:value-of select="count(sm:urlset/sm:url)"/></p>
        <table>
          <tr><th>URL</th><th>Alternates</th><th>Priority</th><th>Lastmod</th></tr>
          <xsl:for-each select="sm:urlset/sm:url">
            <tr>
              <td><a href="{sm:loc}"><xsl:value-of select="sm:loc"/></a></td>
              <td class="alt">
                <xsl:for-each select="xhtml:link">
                  <xsl:value-of select="@hreflang"/><xsl:text> </xsl:text>
                </xsl:for-each>
              </td>
              <td class="n"><xsl:value-of select="sm:priority"/></td>
              <td class="n"><xsl:value-of select="sm:lastmod"/></td>
            </tr>
          </xsl:for-each>
        </table>
      </body>
    </html>
  </xsl:template>
</xsl:stylesheet>
