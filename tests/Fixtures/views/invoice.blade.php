<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<link rel="stylesheet" href="css/style.css">
<style>
@page { @bottom-right { content: "Page " counter(page) " of " counter(pages); font-size: 8pt; } }
</style>
</head>
<body>
<h1 class="brand">Invoice {{ $invoice['number'] }}</h1>
<p>Customer: {{ $invoice['customer'] }}</p>
<img src="img/logo.png" alt="logo" width="40" height="40">
<table>
  <thead><tr><th>Item</th><th>Amount</th></tr></thead>
  <tbody>
  @foreach ($invoice['items'] as $item)
    <tr><td>{{ $item['name'] }}</td><td class="num">{{ $item['amount'] }}</td></tr>
  @endforeach
  </tbody>
</table>
<p class="total">Total: {{ $invoice['total'] }}</p>
</body>
</html>
