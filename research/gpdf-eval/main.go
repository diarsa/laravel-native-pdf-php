// Usage: gpdf-eval <pages> <out.pdf> <font.ttf> — same table workload as krilla_table (40 rows/page).
package main

import (
	"fmt"
	"os"
	"strconv"
	"time"

	"github.com/gpdf-dev/gpdf"
	"github.com/gpdf-dev/gpdf/document"
	"github.com/gpdf-dev/gpdf/template"
)

func main() {
	pages, _ := strconv.Atoi(os.Args[1])
	font, _ := os.ReadFile(os.Args[3])
	t := time.Now()
	doc := gpdf.NewDocument(gpdf.WithPageSize(gpdf.A4), gpdf.WithMargins(document.UniformEdges(document.Mm(15))),
		gpdf.WithFont("Main", font), gpdf.WithDefaultFont("Main", 9))
	rows := make([][]string, 0, pages*40)
	for n := 1; n <= pages*40; n++ {
		rows = append(rows, []string{fmt.Sprintf("INV-%07d", n), fmt.Sprintf("Customer %d Ltd. Ünïcødé", n%9999), fmt.Sprintf("%.2f", float64(n)*1.37), "paid"})
	}
	page := doc.AddPage()
	page.AutoRow(func(r *template.RowBuilder) {
		r.Col(12, func(c *template.ColBuilder) {
			c.Table([]string{"Invoice Number", "Customer", "Amount", "Status"}, rows)
		})
	})
	data, err := doc.Generate()
	if err != nil { panic(err) }
	os.WriteFile(os.Args[2], data, 0644)
	fmt.Fprintf(os.Stderr, "gpdf_ms=%d bytes=%d\n", time.Since(t).Milliseconds(), len(data))
}
