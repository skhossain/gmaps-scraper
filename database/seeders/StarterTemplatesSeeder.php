<?php

namespace Database\Seeders;

use App\Models\Template;
use Illuminate\Database\Seeder;

/**
 * Starter quick replies per business type ({name} = the customer, {company} / {contact} = Templates settings).
 * php artisan db:seed --class=StarterTemplatesSeeder   (safe to run again: titles that exist are skipped)
 */
class StarterTemplatesSeeder extends Seeder
{
    public function run(): void
    {
        $rows = collect([
            ['school', 'School: first reply', "আসসালামু আলাইকুম {name}। আমি {company} থেকে বলছি। আপনার স্কুলের জন্য ছাত্র-ছাত্রী, ফি, অ্যাটেন্ডেন্স ও অভিভাবক নোটিফিকেশন একসাথে সামলানোর সফটওয়্যার আছে। চাইলে ৫ মিনিটের একটি ডেমো দেখাতে পারি। যোগাযোগ: {contact}"],
            ['school', 'School: demo follow-up', "{name}, গতকালের ডেমো সম্পর্কে আপনার মতামত জানতে চাই। কোনো প্রশ্ন থাকলে এখানেই লিখুন। — {company}"],
            ['hospital', 'Hospital: first reply', "আসসালামু আলাইকুম {name}। আমি {company} থেকে বলছি। হাসপাতালের রোগী নিবন্ধন, বিলিং, ডাক্তার সিডিউল ও রিপোর্ট ম্যানেজমেন্টের জন্য আমাদের সফটওয়্যার আছে। বিস্তারিত জানাতে চাই। যোগাযোগ: {contact}"],
            ['hospital', 'Hospital: demo follow-up', "{name}, আমাদের হাসপাতাল ম্যানেজমেন্ট ডেমো নিয়ে আপনার মতামত জানাবেন কি? — {company}"],
            ['doctor', 'Doctor chamber: first reply', "আসসালামু আলাইকুম {name}। আমি {company} থেকে বলছি। চেম্বারের সিরিয়াল, প্রেসক্রিপশন ও রোগীর হিস্ট্রি ডিজিটালভাবে রাখার একটি সহজ সফটওয়্যার আছে। চাইলে ডেমো দেখাতে পারি। যোগাযোগ: {contact}"],
            ['doctor', 'Doctor chamber: follow-up', "{name}, চেম্বার অ্যাপের বিষয়ে আর কোনো প্রশ্ন থাকলে জানাবেন। — {company}"],
            ['supershop', 'Supershop: first reply', "আসসালামু আলাইকুম {name}। আমি {company} থেকে বলছি। আপনার সুপারশপের জন্য POS, স্টক, সাপ্লায়ার ও বিক্রির রিপোর্টের সফটওয়্যার আছে। একটি ছোট ডেমো দেখাতে চাই। যোগাযোগ: {contact}"],
            ['supershop', 'Supershop: follow-up', "{name}, POS ডেমো সম্পর্কে আপনার মতামত জানতে চাই। — {company}"],
            ['tiles', 'Tiles: first reply', "আসসালামু আলাইকুম {name}। আমি {company} থেকে বলছি। টাইলস শোরুমের স্টক, ডিজাইন ক্যাটালগ, কোটেশন ও বাকির হিসাবের সফটওয়্যার আছে। চাইলে ডেমো দেখাতে পারি। যোগাযোগ: {contact}"],
            ['tiles', 'Tiles: follow-up', "{name}, শোরুম সফটওয়্যারের বিষয়ে আর কিছু জানতে চাইলে লিখুন। — {company}"],
        ]);
        foreach ($rows as $r) {
            Template::firstOrCreate(['title' => $r[1]], ['category' => $r[0], 'body' => $r[2]]);
        }
    }
}
