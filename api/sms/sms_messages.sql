-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 25, 2026 at 06:32 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `gts_pesa`
--

-- --------------------------------------------------------

--
-- Table structure for table `sms_messages`
--

CREATE TABLE `sms_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `device_id` bigint(20) UNSIGNED NOT NULL,
  `sender` varchar(100) DEFAULT NULL,
  `message` text NOT NULL,
  `message_hash` char(64) NOT NULL,
  `received_at` datetime DEFAULT NULL,
  `server_received_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `sim_slot` varchar(30) DEFAULT NULL,
  `nonce` varchar(100) DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `signature` varchar(255) DEFAULT NULL,
  `processing_status` enum('received','processed','ignored','failed') NOT NULL DEFAULT 'received',
  `message_category` varchar(50) DEFAULT NULL,
  `processing_error` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `sms_messages`
--

INSERT INTO `sms_messages` (`id`, `message`, `message_category`, `processing_status`) VALUES
(42, 'UKPAT391X9\n Confirmed. Ksh 1.00 from your M-PESA has been used to partially pay your outstanding Fuliza M-PESA. Your available Fuliza M-PESA limit is Ksh 162.67. Your M-PESA balance is 0.00.', 'other_mpesa', 'processed'),
(41, 'UKPOQ3FWMV Confirmed. Ksh1.00 sent to ELVIS  OTUKO 0757041431 on 25/11/26 at 8:08 AM. New M-PESA balance is Ksh315.00. Transaction cost, Ksh0.00.  Amount you can transact within the day is 499,997.00. See all your balances now https://saf.cx/iqIzU', 'balance_notification', 'processed'),
(30, 'UKPAT38XPK\n Confirmed. Ksh 1.00 from your M-PESA has been used to partially pay your outstanding Fuliza M-PESA. Your available Fuliza M-PESA limit is Ksh 161.67. Your M-PESA balance is 0.00.', 'other_mpesa', 'processed'),
(25, 'UKPOQ3FNY3 Confirmed. Ksh1.00 sent to ELVIS  OTUKO 0757041431 on 25/11/26 at 7:35 AM. New M-PESA balance is Ksh316.00. Transaction cost, Ksh0.00.  Amount you can transact within the day is 499,998.00. See all your balances now https://saf.cx/iqIzU', 'balance_notification', 'processed'),
(7, 'UKOOQ3FCTS Confirmed.You have received Ksh1.00 from ELVIS  OTUKO 0790***661 on 24/11/26 at 11:45 PM  New M-PESA balance is Ksh1.00. Invest & earn daily interest with ZIIDI on https://saf.cx/cF6ir', NULL, 'ignored'),
(4, 'UKOAT38O1H Confirmed. Ksh10.00 sent to ELVIS NDOMBI OTUKO 0757041431 on 24/11/26 at 11:29 PM. . New Merchant Account Balance is Ksh71.07. Transaction cost, Ksh0.00. Track your sales on M-PESA business App. Download https://bit.ly/4mcTyU2', NULL, 'ignored');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `sms_messages`
--
ALTER TABLE `sms_messages`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_device_message` (`device_id`,`message_hash`),
  ADD UNIQUE KEY `unique_device_message` (`device_id`,`message_hash`),
  ADD KEY `idx_sms_received` (`received_at`),
  ADD KEY `idx_sms_status` (`processing_status`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `sms_messages`
--
ALTER TABLE `sms_messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=49;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `sms_messages`
--
ALTER TABLE `sms_messages`
  ADD CONSTRAINT `sms_messages_ibfk_1` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
